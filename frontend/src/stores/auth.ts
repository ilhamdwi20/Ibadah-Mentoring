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
export const LOGOUT_PENDING_KEY = 'ihm.logout_pending'

function readLogoutPending(): boolean {
  if (typeof localStorage === 'undefined') return false

  try {
    return localStorage.getItem(LOGOUT_PENDING_KEY) === '1'
  } catch {
    return false
  }
}

function writeLogoutPending(pending: boolean): void {
  if (typeof localStorage === 'undefined') return

  try {
    if (pending) {
      localStorage.setItem(LOGOUT_PENDING_KEY, '1')
    } else {
      localStorage.removeItem(LOGOUT_PENDING_KEY)
    }
  } catch {
    // Abaikan bila penyimpanan diblokir.
  }
}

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

  let restorePromise: Promise<void> | null = null
  let restoreChecked = false
  let expirePromise: Promise<void> | null = null
  let pendingLogoutTask: Promise<void> | null = null

  function applyMe(payload: MePayload): void {
    user.value = payload.user
    consents.value = payload.consents
    privacyNoticeVersion.value = payload.privacy_notice_version
    prayerPreference.value = payload.prayer_preference ?? null
  }

  function clearSessionState(): void {
    user.value = null
    consents.value = null
    privacyNoticeVersion.value = null
    prayerPreference.value = null
    setBearerToken(null)
  }

  /**
   * Cabut sesi di server. Bila gagal karena jaringan, catat flag logout
   * tertunda agar pembukaan aplikasi berikutnya tidak memulihkan sesi lama.
   */
  async function revokeServerSession(): Promise<boolean> {
    try {
      await api.post('/auth/logout')
      writeLogoutPending(false)
      return true
    } catch (caught) {
      if (caught instanceof ApiError && caught.status === 401) {
        writeLogoutPending(false)
        return true
      }

      writeLogoutPending(true)
      return false
    }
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
      writeLogoutPending(false)
      restoreChecked = true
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
    const revoked = await revokeServerSession()

    // SEC-10: logout membersihkan seluruh data lokal (IndexedDB, Cache Storage
    // milik aplikasi, preferensi, tasbih) termasuk saat permintaan logout gagal.
    // Precache app shell Service Worker tidak dihapus agar PWA tetap offline.
    await cleanupLocalData()

    if (!revoked) {
      // cleanupLocalData menghapus semua kunci ihm.*; tulis ulang flag setelahnya.
      writeLogoutPending(true)
    }

    clearSessionState()
    error.value = null
    restoreChecked = true
  }

  /**
   * Akhiri sesi lokal karena server menolak sesi (401): bersihkan data privat
   * dan tampilkan pesan agar pengguna masuk kembali.
   */
  async function expireSession(): Promise<void> {
    if (expirePromise) return expirePromise

    expirePromise = (async () => {
      await cleanupLocalData()
      clearSessionState()
      error.value = 'Sesi berakhir. Silakan masuk kembali.'
      restoreChecked = true
    })().finally(() => {
      expirePromise = null
    })

    return expirePromise
  }

  /**
   * Selesaikan logout tertunda saat koneksi kembali tersedia. Tidak memulihkan
   * sesi apa pun; hanya memastikan cookie sesi lama dicabut di server.
   */
  async function retryPendingLogout(): Promise<void> {
    if (user.value !== null || !readLogoutPending()) return
    if (pendingLogoutTask) return pendingLogoutTask

    pendingLogoutTask = (async () => {
      await revokeServerSession()
    })().finally(() => {
      pendingLogoutTask = null
    })

    return pendingLogoutTask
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

      // BR-20: menarik persetujuan privasi menutup keanggotaan, menonaktifkan
      // akun, dan mencabut semua token. Jangan memanggil /me (akan 401);
      // bersihkan sesi lokal dan tampilkan pesan di layar masuk.
      if (type === 'privacy') {
        await cleanupLocalData()
        clearSessionState()
        error.value =
          'Persetujuan privasi dicabut. Akun Anda dinonaktifkan; hubungi pembina untuk mengaktifkan kembali.'
        restoreChecked = true
        return true
      }

      await fetchMe()
      return true
    } catch (caught) {
      error.value = describeError(caught)
      return false
    }
  }

  async function fetchPrivacyNotice(): Promise<PrivacyNotice | null> {
    const result = await api.get<PrivacyNotice>('/privacy-notice')
    privacyNoticeVersion.value = result.data?.version ?? null
    return result.data
  }

  /**
   * Coba pulihkan sesi dari cookie saat aplikasi dibuka. Single-flight dan
   * hanya sekali per siklus aplikasi; 401 berarti belum masuk, bukan kesalahan.
   *
   * Bila logout sebelumnya gagal menjangkau server, selesaikan logout itu
   * lebih dulu dan jangan memulihkan sesi lama.
   */
  async function restore(): Promise<void> {
    if (user.value !== null || restoreChecked) return

    // Single-flight: pemanggil kedua (mis. penjaga router saat App.vue sudah
    // memulai restore) harus menunggu promise yang sama, bukan langsung lanjut
    // dengan user yang masih kosong.
    if (restorePromise) return restorePromise

    restorePromise = (async () => {
      if (readLogoutPending()) {
        await revokeServerSession()
        restoreChecked = true
        return
      }

      loading.value = true

      try {
        await fetchMe()
        restoreChecked = true
      } catch (caught) {
        if (caught instanceof ApiError && caught.status === 401) {
          restoreChecked = true
        } else {
          error.value = describeError(caught)
        }
      } finally {
        loading.value = false
      }
    })().finally(() => {
      restorePromise = null
    })

    return restorePromise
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
    expireSession,
    retryPendingLogout,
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

    if (caught.code === 'CSRF_TOKEN_INVALID' || caught.code === 'CSRF_TOKEN_MISSING') {
      return 'Sesi keamanan kedaluwarsa. Muat ulang halaman lalu coba lagi.'
    }

    if (caught.code === 'INVALID_RESPONSE') {
      return 'Respons server tidak valid. Coba lagi.'
    }

    return caught.message
  }

  return 'Tidak dapat terhubung ke server. Periksa koneksi lalu coba lagi.'
}
