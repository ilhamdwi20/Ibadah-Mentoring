import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, ApiError } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import type { BookmarkItem, BookmarksPayload } from '@/types/ibadah'

/**
 * Bookmark dan terakhir dibaca privat (FR-QRN-06, UAT-02).
 *
 * - Guest: menekan bookmark / terakhir dibaca hanya memunculkan prompt login,
 *   tanpa permintaan jaringan dan tanpa menyimpan data (tidak ada sinkronisasi).
 * - Pengguna login: data tersimpan di server dan tampil di perangkat lain.
 *   Bila sedang offline, terakhir dibaca diantrikan di localStorage dan
 *   dikirim saat online kembali.
 */

export const PENDING_LAST_READ_KEY = 'ihm.pending_last_read'

interface PendingLastRead {
  surah: number
  ayah: number
  username: string
}

interface ActionResult {
  ok: boolean
  needsLogin?: boolean
  busy?: boolean
  queued?: boolean
  message?: string
}

function readPending(username: string): PendingLastRead | null {
  if (typeof localStorage === 'undefined' || username === '') return null

  try {
    const raw = localStorage.getItem(PENDING_LAST_READ_KEY)

    if (!raw) return null

    const parsed = JSON.parse(raw) as Partial<PendingLastRead>

    if (
      typeof parsed.surah === 'number' &&
      typeof parsed.ayah === 'number' &&
      parsed.surah >= 1 &&
      parsed.surah <= 114 &&
      parsed.ayah >= 1 &&
      parsed.username === username
    ) {
      return { surah: parsed.surah, ayah: parsed.ayah, username: parsed.username }
    }

    return null
  } catch {
    return null
  }
}

function writePending(pending: PendingLastRead | null): void {
  if (typeof localStorage === 'undefined') return

  try {
    if (pending === null) {
      localStorage.removeItem(PENDING_LAST_READ_KEY)
    } else {
      localStorage.setItem(PENDING_LAST_READ_KEY, JSON.stringify(pending))
    }
  } catch {
    // Abaikan bila penyimpanan diblokir.
  }
}

function errorMessage(caught: unknown): string {
  if (caught instanceof ApiError) return caught.message

  return 'Tidak dapat terhubung ke server. Periksa koneksi lalu coba lagi.'
}

export const useBookmarksStore = defineStore('bookmarks', () => {
  const auth = useAuthStore()

  const bookmarks = ref<BookmarkItem[]>([])
  const lastRead = ref<BookmarkItem | null>(null)
  const loading = ref(false)
  const loaded = ref(false)
  const error = ref<string | null>(null)
  const pending = ref<PendingLastRead | null>(null)
  const busy = ref<Record<string, boolean>>({})

  function markBusy(key: string, value: boolean): void {
    busy.value = { ...busy.value, [key]: value }
  }

  function isRemoving(id: number): boolean {
    return busy.value[`id:${id}`] === true
  }

  function isBusy(surah: number, ayah: number): boolean {
    if (busy.value[`${surah}:${ayah}`] === true) return true

    const item = bookmarkFor(surah, ayah)

    return item !== undefined && isRemoving(item.id)
  }

  function reset(): void {
    bookmarks.value = []
    lastRead.value = null
    loading.value = false
    loaded.value = false
    error.value = null
    pending.value = null
    busy.value = {}
    writePending(null)
  }

  function bookmarkFor(surah: number, ayah: number): BookmarkItem | undefined {
    return bookmarks.value.find((item) => item.surah === surah && item.ayah === ayah)
  }

  function isBookmarked(surah: number, ayah: number): boolean {
    return bookmarkFor(surah, ayah) !== undefined
  }

  async function flushPending(): Promise<void> {
    const username = auth.user?.username

    if (!auth.isAuthenticated || !username) return

    const queued =
      pending.value?.username === username ? pending.value : readPending(username)

    if (!queued) {
      pending.value = null

      return
    }

    try {
      const response = await api.put<BookmarkItem>('/bookmarks/last-read', {
        surah: queued.surah,
        ayah: queued.ayah,
      })

      lastRead.value = response.data
      pending.value = null
      writePending(null)
      error.value = null
    } catch {
      pending.value = queued
      writePending(queued)
    }
  }

  async function load(): Promise<void> {
    if (!auth.isAuthenticated) {
      reset()
      return
    }

    const username = auth.user?.username

    if (!username) {
      reset()
      return
    }

    pending.value = readPending(username)
    loading.value = true
    error.value = null

    try {
      await flushPending()

      const response = await api.get<BookmarksPayload>('/bookmarks')

      bookmarks.value = Array.isArray(response.data?.bookmarks) ? response.data.bookmarks : []
      lastRead.value = response.data?.last_read ?? null
      loaded.value = true
    } catch (caught) {
      error.value = errorMessage(caught)
    } finally {
      loading.value = false
    }
  }

  async function add(surah: number, ayah: number, note?: string): Promise<ActionResult> {
    if (!auth.isAuthenticated) {
      return {
        ok: false,
        needsLogin: true,
        message: 'Masuk untuk menyimpan bookmark di semua perangkat Anda.',
      }
    }

    const key = `${surah}:${ayah}`

    if (busy.value[key]) return { ok: false, busy: true }

    markBusy(key, true)
    error.value = null

    try {
      const payload: Record<string, unknown> = { surah, ayah }

      if (note !== undefined && note.trim() !== '') payload.note = note.trim()

      const response = await api.post<BookmarkItem>('/bookmarks', payload)
      const item = response.data

      bookmarks.value = [item, ...bookmarks.value.filter((existing) => existing.id !== item.id)]

      return { ok: true }
    } catch (caught) {
      const message = errorMessage(caught)
      error.value = message

      return { ok: false, message }
    } finally {
      markBusy(key, false)
    }
  }

  async function remove(id: number): Promise<ActionResult> {
    if (!auth.isAuthenticated) {
      return { ok: false, needsLogin: true, message: 'Masuk untuk mengelola bookmark Anda.' }
    }

    const key = `id:${id}`

    if (busy.value[key]) return { ok: false, busy: true }

    markBusy(key, true)
    error.value = null

    try {
      await api.delete(`/bookmarks/${id}`)
      bookmarks.value = bookmarks.value.filter((item) => item.id !== id)

      return { ok: true }
    } catch (caught) {
      const message = errorMessage(caught)
      error.value = message

      return { ok: false, message }
    } finally {
      markBusy(key, false)
    }
  }

  async function toggle(surah: number, ayah: number): Promise<ActionResult> {
    if (!auth.isAuthenticated) {
      return {
        ok: false,
        needsLogin: true,
        message: 'Masuk untuk menyimpan bookmark di semua perangkat Anda.',
      }
    }

    // Cegah ketukan ganda mengirim POST/DELETE kedua sebelum respons pertama tiba.
    if (isBusy(surah, ayah)) return { ok: false, busy: true }

    const existing = bookmarkFor(surah, ayah)

    return existing ? remove(existing.id) : add(surah, ayah)
  }

  async function setLastRead(surah: number, ayah: number): Promise<ActionResult> {
    // UAT-02: guest tidak disinkronkan; cukup diminta masuk.
    if (!auth.isAuthenticated) {
      return {
        ok: false,
        needsLogin: true,
        message: 'Masuk untuk menyimpan terakhir dibaca di semua perangkat Anda.',
      }
    }

    error.value = null

    try {
      const response = await api.put<BookmarkItem>('/bookmarks/last-read', { surah, ayah })
      lastRead.value = response.data
      pending.value = null
      writePending(null)

      return { ok: true }
    } catch (caught) {
      if (caught instanceof ApiError) {
        error.value = caught.message

        return { ok: false, message: caught.message }
      }

      const queued: PendingLastRead = {
        surah,
        ayah,
        username: auth.user?.username ?? '',
      }
      pending.value = queued
      writePending(queued)

      return {
        ok: false,
        queued: true,
        message: 'Perangkat sedang offline. Terakhir dibaca akan disinkronkan saat online.',
      }
    }
  }

  return {
    bookmarks,
    lastRead,
    loading,
    loaded,
    error,
    pending,
    reset,
    bookmarkFor,
    isBookmarked,
    isBusy,
    isRemoving,
    flushPending,
    load,
    add,
    remove,
    toggle,
    setLastRead,
  }
})
