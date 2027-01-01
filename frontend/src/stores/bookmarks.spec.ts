import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/api/client', async () => {
  const actual = await vi.importActual<typeof import('@/api/client')>('@/api/client')

  return {
    ...actual,
    api: {
      get: vi.fn(),
      post: vi.fn(),
      put: vi.fn(),
      patch: vi.fn(),
      delete: vi.fn(),
    },
  }
})

import { api, ApiError } from '@/api/client'
import { useAuthStore } from './auth'
import { PENDING_LAST_READ_KEY, useBookmarksStore } from './bookmarks'
import type { BookmarkItem } from '@/types/ibadah'

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
  post: ReturnType<typeof vi.fn>
  put: ReturnType<typeof vi.fn>
  delete: ReturnType<typeof vi.fn>
}

function makeUser() {
  return {
    id: 7,
    username: 'budi',
    name: 'Budi Santoso',
    role: 'user' as const,
    gender: 'L' as const,
    must_change_password: false,
    pending_group_id: null,
    planned_join_date: null,
    deactivated_at: null,
    created_at: '2026-01-01 00:00:00',
    updated_at: '2026-01-01 00:00:00',
  }
}

function makeBookmark(overrides: Partial<BookmarkItem> = {}): BookmarkItem {
  return {
    id: 1,
    type: 'bookmark',
    surah: 2,
    ayah: 255,
    surah_name: 'Al-Baqarah',
    note: null,
    ayah_text: { arabic: 'اللَّهُ لَا إِلَٰهَ إِلَّا هُوَ', translation: 'Allah, tidak ada Tuhan selain Dia.' },
    created_at: '2026-12-31 08:00:00',
    updated_at: '2026-12-31 08:00:00',
    ...overrides,
  }
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  localStorage.clear()
})

describe('bookmark dan terakhir dibaca privat (FR-QRN-06, UAT-02)', () => {
  it('asks guests to sign in without calling the API or syncing locally', async () => {
    const bookmarks = useBookmarksStore()

    expect(bookmarks.isBookmarked(2, 255)).toBe(false)
    expect((await bookmarks.add(2, 255)).needsLogin).toBe(true)
    expect((await bookmarks.toggle(2, 255)).needsLogin).toBe(true)
    expect((await bookmarks.setLastRead(2, 255)).needsLogin).toBe(true)

    expect(bookmarks.bookmarks).toEqual([])
    expect(bookmarks.lastRead).toBeNull()
    expect(localStorage.getItem(PENDING_LAST_READ_KEY)).toBeNull()
    expect(mockedApi.get).not.toHaveBeenCalled()
    expect(mockedApi.post).not.toHaveBeenCalled()
    expect(mockedApi.put).not.toHaveBeenCalled()
    expect(mockedApi.delete).not.toHaveBeenCalled()
  })

  it('loads bookmarks and last read for the signed-in user', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    const item = makeBookmark()
    const lastRead = makeBookmark({ id: 9, type: 'last_read', surah: 1, ayah: 1, surah_name: 'Al-Fatihah' })
    mockedApi.get.mockResolvedValue({ data: { bookmarks: [item], last_read: lastRead } })
    const bookmarks = useBookmarksStore()

    await bookmarks.load()

    expect(mockedApi.get).toHaveBeenCalledWith('/bookmarks')
    expect(bookmarks.loaded).toBe(true)
    expect(bookmarks.error).toBeNull()
    expect(bookmarks.isBookmarked(2, 255)).toBe(true)
    expect(bookmarks.bookmarkFor(1, 1)).toBeUndefined()
    expect(bookmarks.lastRead?.id).toBe(9)
  })

  it('adds and removes a bookmark through the API', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    const item = makeBookmark()
    mockedApi.post.mockResolvedValue({ data: item })
    mockedApi.delete.mockResolvedValue({ data: { id: 1, deleted: true } })
    const bookmarks = useBookmarksStore()

    expect(await bookmarks.add(2, 255)).toEqual({ ok: true })
    expect(mockedApi.post).toHaveBeenCalledWith('/bookmarks', { surah: 2, ayah: 255 })
    expect(bookmarks.isBookmarked(2, 255)).toBe(true)

    expect(await bookmarks.toggle(2, 255)).toEqual({ ok: true })
    expect(mockedApi.delete).toHaveBeenCalledWith('/bookmarks/1')
    expect(bookmarks.isBookmarked(2, 255)).toBe(false)
  })

  it('surfaces an API error when adding a bookmark fails', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    mockedApi.post.mockRejectedValue(new ApiError(404, { code: 'AYAH_NOT_FOUND', message: 'Ayat tidak ditemukan.' }))
    const bookmarks = useBookmarksStore()

    const result = await bookmarks.add(114, 7)

    expect(result).toEqual({ ok: false, message: 'Ayat tidak ditemukan.' })
    expect(bookmarks.error).toBe('Ayat tidak ditemukan.')
    expect(bookmarks.bookmarks).toEqual([])
  })

  it('saves last read to the server and clears any pending entry', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    localStorage.setItem(
      PENDING_LAST_READ_KEY,
      JSON.stringify({ surah: 2, ayah: 10, username: 'budi' }),
    )
    const saved = makeBookmark({ id: 5, type: 'last_read', surah: 3, ayah: 7 })
    mockedApi.put.mockResolvedValue({ data: saved })
    const bookmarks = useBookmarksStore()

    expect(await bookmarks.setLastRead(3, 7)).toEqual({ ok: true })

    expect(mockedApi.put).toHaveBeenCalledWith('/bookmarks/last-read', { surah: 3, ayah: 7 })
    expect(bookmarks.lastRead?.id).toBe(5)
    expect(bookmarks.pending).toBeNull()
    expect(localStorage.getItem(PENDING_LAST_READ_KEY)).toBeNull()
  })

  it('queues last read while offline and flushes it before loading', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    mockedApi.put.mockRejectedValueOnce(new Error('Failed to fetch'))
    const bookmarks = useBookmarksStore()

    const queued = await bookmarks.setLastRead(4, 12)

    expect(queued.ok).toBe(false)
    expect(queued.queued).toBe(true)
    expect(bookmarks.pending).toEqual({ surah: 4, ayah: 12, username: 'budi' })
    expect(JSON.parse(localStorage.getItem(PENDING_LAST_READ_KEY) ?? 'null')).toEqual({
      surah: 4,
      ayah: 12,
      username: 'budi',
    })

    const saved = makeBookmark({ id: 6, type: 'last_read', surah: 4, ayah: 12 })
    mockedApi.put.mockResolvedValueOnce({ data: saved })
    mockedApi.get.mockResolvedValue({ data: { bookmarks: [], last_read: saved } })

    await bookmarks.load()

    expect(mockedApi.put).toHaveBeenCalledWith('/bookmarks/last-read', { surah: 4, ayah: 12 })
    expect(mockedApi.get).toHaveBeenCalledWith('/bookmarks')
    expect(bookmarks.pending).toBeNull()
    expect(localStorage.getItem(PENDING_LAST_READ_KEY)).toBeNull()
    expect(bookmarks.lastRead?.id).toBe(6)
  })

  it('shows an API error instead of queueing when last read is rejected', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    mockedApi.put.mockRejectedValue(new ApiError(404, { code: 'AYAH_NOT_FOUND', message: 'Ayat tidak ditemukan.' }))
    const bookmarks = useBookmarksStore()

    const result = await bookmarks.setLastRead(114, 7)

    expect(result).toEqual({ ok: false, message: 'Ayat tidak ditemukan.' })
    expect(bookmarks.error).toBe('Ayat tidak ditemukan.')
    expect(bookmarks.pending).toBeNull()
    expect(localStorage.getItem(PENDING_LAST_READ_KEY)).toBeNull()
  })

  it('does not flush a queued last read that belongs to a different username', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    localStorage.setItem(
      PENDING_LAST_READ_KEY,
      JSON.stringify({ surah: 4, ayah: 12, username: 'siti' }),
    )
    mockedApi.get.mockResolvedValue({ data: { bookmarks: [], last_read: null } })
    const bookmarks = useBookmarksStore()

    await bookmarks.load()

    expect(mockedApi.put).not.toHaveBeenCalled()
    expect(bookmarks.pending).toBeNull()
    expect(bookmarks.lastRead).toBeNull()
  })

  it('ignores a double bookmark tap while the first request is still in flight', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    let resolvePost: (value: unknown) => void = () => undefined
    mockedApi.post.mockImplementation(
      () =>
        new Promise((resolve) => {
          resolvePost = resolve
        }),
    )
    const bookmarks = useBookmarksStore()

    const first = bookmarks.toggle(2, 255)
    const second = await bookmarks.toggle(2, 255)

    expect(second).toEqual({ ok: false, busy: true })
    expect(bookmarks.isBusy(2, 255)).toBe(true)
    expect(mockedApi.post).toHaveBeenCalledTimes(1)

    resolvePost({ data: makeBookmark() })
    expect(await first).toEqual({ ok: true })
    expect(bookmarks.isBusy(2, 255)).toBe(false)
    expect(bookmarks.isBookmarked(2, 255)).toBe(true)
  })

  it('clears in-memory and queued data on logout reset', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    const item = makeBookmark()
    const lastRead = makeBookmark({ id: 9, type: 'last_read' })
    mockedApi.get.mockResolvedValue({ data: { bookmarks: [item], last_read: lastRead } })
    const bookmarks = useBookmarksStore()

    await bookmarks.load()
    expect(bookmarks.isBookmarked(2, 255)).toBe(true)

    bookmarks.reset()

    expect(bookmarks.bookmarks).toEqual([])
    expect(bookmarks.lastRead).toBeNull()
    expect(bookmarks.loaded).toBe(false)
    expect(bookmarks.pending).toBeNull()
    expect(localStorage.getItem(PENDING_LAST_READ_KEY)).toBeNull()
  })
})
