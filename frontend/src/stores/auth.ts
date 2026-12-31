import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { api, ApiError, setBearerToken } from '@/api/client'
import { cleanupLocalData } from '@/lib/offlineCleanup'
import type { ConsentType, MePayload, PrivacyNotice, Role, User } from '@/types/api'
import type { City } from '@/types/ibadah'

/**
 * Status sesi pengguna (Fase 1).
 *
 * FR-AUTH-03: selama `must_change_password` aktif, aplikasi hanya membolehkan
 * layar ganti password. Router memeriksa `needsPasswordChange`.
 */
export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const consents = ref<MePayload['consents'] | null>(null)
  const privacyNoticeVersion = ref<string | null>(null)
  const prayerPreference = ref<City | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  const isAuthenticated = computed(() => user.value !== null)
  const needsPasswordChange = computed(() => user.value?.must_change_password === true)
  const role = computed<Role | null>(() => user.value?.role ?? null)
  const isAdmin = computed(() => role.value === 'admin' || role.value === 'super_admin')
  const isSuperAdmin = computed(() => role.value === 'super_admin')

  function applyMe(payload: MePayload): void {
    user.value = payload.user
    consents.value = payload.consents
    privacyNoticeVersion.value = payload.privacy_notice_version
    prayerPreference.value = payload.prayer_preference ?? null
  }

  async function login(username: string, password: string): Promise<boolean> {
    loading.value = true
    error.value = null

    try {
      const result = await api.post<{ user: User; token: string | null }>('/auth/login', {
        username,
        password,
        client: 'web',
      })

      if (result.data.token) {
        setBearerToken(result.data.token)
      }

      await fetchMe()
      return true
    } catch (caught) {
      error.value = describeError(caught)
      return false
    } finally {
      loading.value = false
    }
  }

  async function fetchMe(): Promise<void> {
    const result = await api.get<MePayload>('/me')
    applyMe(result.data)
  }

  async function logout(): Promise<void> {
    try {
      await api.post('/auth/logout')
    } catch {
      // Token mungkin sudah kedaluwarsa; sesi lokal tetap dibersihkan.
    }

    // SEC-10: logout membersihkan seluruh data lokal (IndexedDB, Cache Storage,
    // preferensi, tasbih) termasuk saat permintaan logout gagal.
    await cleanupLocalData()

    user.value = null
    consents.value = null
    privacyNoticeVersion.value = null
    prayerPreference.value = null
    setBearerToken(null)
  }

  async function changePassword(currentPassword: string, newPassword: string): Promise<boolean> {
    error.value = null

    try {
      await api.post('/auth/change-password', {
        current_password: currentPassword,
        new_password: newPassword,
      })

      // Semua token dicabut setelah ganti password, jadi sesi lokal diakhiri.
      await logout()
      return true
    } catch (caught) {
      error.value = describeError(caught)
      return false
    }
  }

  async function grantConsent(type: ConsentType): Promise<boolean> {
    error.value = null

    try {
      await api.post('/me/consents', { type })
      await fetchMe()
      return true
    } catch (caught) {
      error.value = describeError(caught)
      return false
    }
  }

  async function revokeConsent(type: ConsentType): Promise<boolean> {
    error.value = null

    try {
      await api.delete(`/me/consents/${type}`)
      await fetchMe()
      return true
    } catch (caught) {
      error.value = describeError(caught)
      return false
    }
  }

  async function fetchPrivacyNotice(): Promise<PrivacyNotice | null> {
    const result = await api.get<PrivacyNotice>('/privacy-notice')
    return result.data
  }

  /**
   * Coba pulihkan sesi dari cookie saat aplikasi dibuka.
   * 401 berarti belum masuk, bukan kesalahan.
   */
  async function restore(): Promise<void> {
    loading.value = true

    try {
      await fetchMe()
    } catch (caught) {
      if (!(caught instanceof ApiError) || caught.status !== 401) {
        error.value = describeError(caught)
      }
    } finally {
      loading.value = false
    }
  }

  return {
    user,
    consents,
    privacyNoticeVersion,
    prayerPreference,
    loading,
    error,
    isAuthenticated,
    needsPasswordChange,
    role,
    isAdmin,
    isSuperAdmin,
    login,
    logout,
    fetchMe,
    changePassword,
    grantConsent,
    revokeConsent,
    fetchPrivacyNotice,
    restore,
  }
})

/** Ubah galat API menjadi kalimat yang bisa ditampilkan. */
export function describeError(caught: unknown): string {
  if (caught instanceof ApiError) {
    if (caught.code === 'TOO_MANY_ATTEMPTS') {
      return 'Terlalu banyak percobaan masuk. Coba lagi dalam 15 menit.'
    }

    if (caught.code === 'TEMP_PASSWORD_EXPIRED') {
      return 'Password sementara sudah kedaluwarsa. Minta pembina mereset.'
    }

    if (caught.code === 'UNAUTHENTICATED') {
      return 'Sesi berakhir. Silakan masuk kembali.'
    }

    return caught.message
  }

  return 'Tidak dapat terhubung ke server. Periksa koneksi lalu coba lagi.'
}
