import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, ApiError } from '@/api/client'
import {
  componentForSession,
  componentLabel,
  newIdempotencyKey,
  normalizePages,
  type MatsuratSession,
} from '@/lib/yaumiyah'
import { useAuthStore } from '@/stores/auth'

/**
 * Pintasan "Catat ke Yaumiyah" setelah Al-Ma'tsurat (FR-QRN-07, BR-04).
 *
 * - Hanya untuk peserta (`role: user`) yang login.
 * - Tanggal acuan diambil dari `GET /yaumiyah/stats` (`as_of`) sehingga
 *   mengikuti zona waktu kelompok, bukan zona perangkat.
 * - Pada tanggal halangan tombol dan tawaran tilawah tidak ditampilkan dan
 *   tidak ada permintaan tulis yang dikirim.
 * - PATCH log memakai `row_version`; entri tilawah memakai `idempotency_key`
 *   yang dipakai ulang saat mencoba lagi, sehingga ketukan ganda tidak
 *   menggandakan data.
 */

export interface YaumiyahLogItem {
  log_date: string
  row_version: number
  is_halangan: boolean
  excluded_components: string[]
  editable: boolean
  matsurat_am: boolean | null
  matsurat_pm: boolean | null
  tilawah_pages?: number
  [key: string]: unknown
}

export interface YaumiyahStatsPayload {
  as_of: string
  timezone?: string
}

interface TilawahResult {
  daily_total_pages?: number
}

export interface ShortcutResult {
  ok: boolean
  needsLogin?: boolean
  already?: boolean
  hidden?: boolean
  message?: string
}

interface PendingTilawah {
  key: string
  date: string
  session: MatsuratSession
  pages: number
}

export const useYaumiyahShortcutStore = defineStore('yaumiyahShortcut', () => {
  const auth = useAuthStore()

  const loaded = ref(false)
  const loading = ref(false)
  const available = ref(false)
  const loadError = ref<string | null>(null)
  const today = ref<string | null>(null)
  const timezone = ref<string | null>(null)
  const log = ref<YaumiyahLogItem | null>(null)
  const submittingMatsurat = ref(false)
  const submittingTilawah = ref(false)
  const message = ref<string | null>(null)
  const error = ref<string | null>(null)

  let loadGeneration = 0
  let refreshGeneration = 0
  let matsuratTask: Promise<ShortcutResult> | null = null
  let tilawahTask: Promise<ShortcutResult> | null = null
  let pendingTilawah: PendingTilawah | null = null

  function isParticipant(): boolean {
    return auth.isAuthenticated && auth.user?.role === 'user'
  }

  function isHalangan(session: MatsuratSession): boolean {
    const item = log.value

    if (!item) return false

    const component = componentForSession(session)
    const excluded = Array.isArray(item.excluded_components) ? item.excluded_components : []

    return (
      item.is_halangan === true ||
      excluded.includes(component) ||
      excluded.includes('tilawah')
    )
  }

  function alreadyRecorded(session: MatsuratSession): boolean {
    const item = log.value

    if (!item) return false

    return item[componentForSession(session)] === true
  }

  function canShow(session: MatsuratSession): boolean {
    return (
      isParticipant() &&
      loaded.value &&
      available.value &&
      log.value !== null &&
      log.value.editable !== false &&
      !isHalangan(session)
    )
  }

  async function refreshLog(): Promise<void> {
    if (!isParticipant()) return

    const generation = loadGeneration
    const refreshId = ++refreshGeneration
    const actorId = auth.user?.id
    const isCurrent = (): boolean =>
      isParticipant() &&
      auth.user?.id === actorId &&
      generation === loadGeneration &&
      refreshId === refreshGeneration

    try {
      const statsResponse = await api.get<YaumiyahStatsPayload>('/yaumiyah/stats')

      if (!isCurrent()) return

      const asOf = statsResponse.data?.as_of

      if (!asOf) return

      const logsResponse = await api.get<YaumiyahLogItem[]>('/yaumiyah/logs', { date: asOf })

      if (!isCurrent()) return

      const items = Array.isArray(logsResponse.data) ? logsResponse.data : []
      const item = items.find((entry) => entry.log_date === asOf) ?? items[0] ?? null

      today.value = asOf
      timezone.value = statsResponse.data?.timezone ?? null
      log.value = item
      available.value = item !== null
    } catch {
      // Biarkan data lama dipakai; kesalahan berikutnya akan tampil saat aksi.
    }
  }

  async function load(session: MatsuratSession): Promise<void> {
    void session
    loadGeneration += 1
    refreshGeneration += 1
    const generation = loadGeneration

    loaded.value = false
    available.value = false
    loadError.value = null
    error.value = null
    message.value = null
    log.value = null
    today.value = null
    timezone.value = null
    pendingTilawah = null

    if (!auth.isAuthenticated) {
      loaded.value = true
      return
    }

    if (!isParticipant()) {
      loaded.value = true
      return
    }

    loading.value = true

    try {
      const statsResponse = await api.get<YaumiyahStatsPayload>('/yaumiyah/stats')
      const asOf = statsResponse.data?.as_of

      if (!asOf) throw new Error('Tanggal Yaumiyah tidak tersedia.')

      const logsResponse = await api.get<YaumiyahLogItem[]>('/yaumiyah/logs', { date: asOf })

      if (generation !== loadGeneration) return

      const items = Array.isArray(logsResponse.data) ? logsResponse.data : []
      const item = items.find((entry) => entry.log_date === asOf) ?? items[0] ?? null

      today.value = asOf
      timezone.value = statsResponse.data?.timezone ?? null
      log.value = item
      available.value = item !== null
    } catch (caught) {
      if (generation !== loadGeneration) return

      available.value = false
      log.value = null

      if (caught instanceof ApiError) {
        // Bukan peserta aktif atau peran tidak diizinkan: sembunyikan tanpa pesan.
        loadError.value =
          caught.code === 'NOT_PARTICIPANT' || caught.code === 'ROLE_FORBIDDEN' || caught.status === 403
            ? null
            : caught.message
      } else {
        loadError.value = 'Tidak dapat memeriksa status Yaumiyah. Pintasan disembunyikan sampai online.'
      }
    } finally {
      if (generation === loadGeneration) {
        loading.value = false
        loaded.value = true
      }
    }
  }

  function recordMatsurat(session: MatsuratSession): Promise<ShortcutResult> {
    if (!auth.isAuthenticated) {
      return Promise.resolve({
        ok: false,
        needsLogin: true,
        message: 'Masuk untuk mencatat Al-Ma\'tsurat ke Yaumiyah.',
      })
    }

    if (!isParticipant()) {
      return Promise.resolve({ ok: false, message: 'Hanya peserta yang memiliki catatan Yaumiyah.' })
    }

    if (matsuratTask) return matsuratTask

    matsuratTask = (async (): Promise<ShortcutResult> => {
      const item = log.value

      if (loading.value || item === null || today.value === null || !available.value) {
        return { ok: false, message: 'Status Yaumiyah belum tersedia.' }
      }

      if (isHalangan(session)) {
        return { ok: false, hidden: true, message: 'Al-Ma\'tsurat dikecualikan pada tanggal halangan.' }
      }

      const component = componentForSession(session)

      if (item[component] === true) {
        message.value = `${componentLabel(component)} sudah tercatat di Yaumiyah hari ini.`

        return { ok: true, already: true }
      }

      submittingMatsurat.value = true
      error.value = null
      message.value = null

      try {
        const response = await api.patch<YaumiyahLogItem>(`/yaumiyah/logs/${item.log_date}`, {
          row_version: item.row_version,
          [component]: true,
        })
        const updated = response.data && typeof response.data === 'object' ? response.data : null

        log.value = updated ? { ...item, ...updated } : { ...item, [component]: true, row_version: item.row_version + 1 }
        message.value = `${componentLabel(component)} tercatat di Yaumiyah.`

        return { ok: true }
      } catch (caught) {
        if (caught instanceof ApiError) {
          if (caught.code === 'VERSION_CONFLICT') {
            error.value = 'Data Yaumiyah berubah di perangkat lain. Data dimuat ulang, silakan periksa lalu coba lagi.'
            void refreshLog()

            return { ok: false, message: error.value }
          }

          if (caught.code === 'HALANGAN_COMPONENT_EXCLUDED') {
            error.value = 'Komponen ini tidak dapat diisi pada tanggal halangan.'
            void refreshLog()

            return { ok: false, hidden: true, message: error.value }
          }

          if (caught.code === 'PRIVACY_CONSENT_REQUIRED') {
            // Pemberitahuan material baru: segarkan status persetujuan agar
            // layar privasi menawarkan persetujuan ulang.
            void auth.fetchMe().catch(() => undefined)
          }

          error.value = caught.message

          return { ok: false, message: error.value }
        }

        error.value = 'Tidak dapat terhubung ke server. Periksa koneksi lalu coba lagi.'

        return { ok: false, message: error.value }
      } finally {
        submittingMatsurat.value = false
      }
    })()

    return matsuratTask.finally(() => {
      matsuratTask = null
    })
  }

  function recordTilawah(pagesRaw: unknown, session: MatsuratSession): Promise<ShortcutResult> {
    if (!auth.isAuthenticated) {
      return Promise.resolve({
        ok: false,
        needsLogin: true,
        message: 'Masuk untuk mencatat tilawah ke Yaumiyah.',
      })
    }

    if (!isParticipant()) {
      return Promise.resolve({ ok: false, message: 'Hanya peserta yang memiliki catatan Yaumiyah.' })
    }

    if (tilawahTask) return tilawahTask

    const pages = normalizePages(pagesRaw)

    if (pages === null) {
      const validationMessage = 'Jumlah halaman tilawah harus bilangan bulat 1–999.'
      error.value = validationMessage
      message.value = null

      return Promise.resolve({ ok: false, message: validationMessage })
    }

    tilawahTask = (async (): Promise<ShortcutResult> => {
      const item = log.value
      const date = today.value

      if (loading.value || item === null || date === null || !available.value) {
        return { ok: false, message: 'Status Yaumiyah belum tersedia.' }
      }

      if (isHalangan(session)) {
        return { ok: false, hidden: true, message: 'Tilawah dikecualikan pada tanggal halangan.' }
      }

      submittingTilawah.value = true
      error.value = null
      message.value = null

      try {
        // Kunci yang sama dipakai ulang untuk percobaan ulang dengan isi sama.
        if (
          pendingTilawah === null ||
          pendingTilawah.date !== date ||
          pendingTilawah.session !== session ||
          pendingTilawah.pages !== pages
        ) {
          pendingTilawah = {
            key: newIdempotencyKey(date, session),
            date,
            session,
            pages,
          }
        }

        const response = await api.post<TilawahResult>('/yaumiyah/tilawah', {
          log_date: pendingTilawah.date,
          pages: pendingTilawah.pages,
          source: 'quran',
          idempotency_key: pendingTilawah.key,
        })

        pendingTilawah = null
        const total = response.data?.daily_total_pages

        message.value =
          typeof total === 'number'
            ? `Tilawah ${pages} halaman tercatat (total hari ini ${total} halaman).`
            : `Tilawah ${pages} halaman tercatat.`

        return { ok: true }
      } catch (caught) {
        if (caught instanceof ApiError) {
          if (caught.code === 'HALANGAN_COMPONENT_EXCLUDED') {
            error.value = 'Komponen tilawah dikecualikan pada tanggal halangan.'
            void refreshLog()

            return { ok: false, hidden: true, message: error.value }
          }

          if (caught.code === 'IDEMPOTENCY_CONFLICT') {
            pendingTilawah = null
          }

          if (caught.code === 'PRIVACY_CONSENT_REQUIRED') {
            void auth.fetchMe().catch(() => undefined)
          }

          error.value = caught.message

          return { ok: false, message: error.value }
        }

        error.value = 'Tidak dapat terhubung ke server. Periksa koneksi lalu coba lagi.'

        return { ok: false, message: error.value }
      } finally {
        submittingTilawah.value = false
      }
    })()

    return tilawahTask.finally(() => {
      tilawahTask = null
    })
  }

  function reset(): void {
    loadGeneration += 1
    refreshGeneration += 1
    loaded.value = false
    loading.value = false
    available.value = false
    loadError.value = null
    today.value = null
    timezone.value = null
    log.value = null
    submittingMatsurat.value = false
    submittingTilawah.value = false
    message.value = null
    error.value = null
    matsuratTask = null
    tilawahTask = null
    pendingTilawah = null
  }

  return {
    loaded,
    loading,
    available,
    loadError,
    today,
    timezone,
    log,
    submittingMatsurat,
    submittingTilawah,
    message,
    error,
    isParticipant,
    isHalangan,
    alreadyRecorded,
    canShow,
    load,
    refreshLog,
    recordMatsurat,
    recordTilawah,
    reset,
  }
})
