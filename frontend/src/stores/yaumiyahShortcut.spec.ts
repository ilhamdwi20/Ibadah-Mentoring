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
import { useYaumiyahShortcutStore } from './yaumiyahShortcut'

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
  post: ReturnType<typeof vi.fn>
  patch: ReturnType<typeof vi.fn>
}

function makeUser(role: 'user' | 'admin' = 'user') {
  return {
    id: 7,
    username: 'budi',
    name: 'Budi Santoso',
    role,
    gender: 'L' as const,
    must_change_password: false,
    pending_group_id: null,
    planned_join_date: null,
    deactivated_at: null,
    created_at: '2026-01-01 00:00:00',
    updated_at: '2026-01-01 00:00:00',
  }
}

function makeLog(overrides: Record<string, unknown> = {}) {
  return {
    log_date: '2026-12-31',
    row_version: 2,
    is_halangan: false,
    excluded_components: [] as string[],
    editable: true,
    matsurat_am: false,
    matsurat_pm: false,
    tilawah_pages: 0,
    ...overrides,
  }
}

function installApi(log: ReturnType<typeof makeLog>): void {
  mockedApi.get.mockImplementation(async (path: string) => {
    if (path === '/yaumiyah/stats') {
      return { data: { as_of: '2026-12-31', timezone: 'Asia/Jakarta' } }
    }

    if (path === '/yaumiyah/logs') {
      return { data: [log] }
    }

    throw new Error(`Unexpected GET ${path}`)
  })
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  localStorage.clear()
})

describe('pintasan "Catat ke Yaumiyah" (FR-QRN-07, BR-04)', () => {
  it('asks guests to sign in without calling the API or syncing locally', async () => {
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    expect(shortcut.loaded).toBe(true)
    expect(shortcut.available).toBe(false)
    expect(shortcut.canShow('pagi')).toBe(false)
    expect(mockedApi.get).not.toHaveBeenCalled()

    expect((await shortcut.recordMatsurat('pagi')).needsLogin).toBe(true)
    expect((await shortcut.recordTilawah(2, 'pagi')).needsLogin).toBe(true)
    expect(mockedApi.patch).not.toHaveBeenCalled()
    expect(mockedApi.post).not.toHaveBeenCalled()
  })

  it('hides the shortcut for non-participants such as admins', async () => {
    const auth = useAuthStore()
    auth.user = makeUser('admin')
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    expect(shortcut.loaded).toBe(true)
    expect(shortcut.available).toBe(false)
    expect(shortcut.canShow('pagi')).toBe(false)
    expect(mockedApi.get).not.toHaveBeenCalled()
    expect((await shortcut.recordMatsurat('pagi')).ok).toBe(false)
    expect(mockedApi.patch).not.toHaveBeenCalled()
  })

  it('loads the Yaumiyah date from server stats (group timezone)', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(makeLog())
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    expect(shortcut.today).toBe('2026-12-31')
    expect(shortcut.timezone).toBe('Asia/Jakarta')
    expect(shortcut.available).toBe(true)
    expect(shortcut.canShow('pagi')).toBe(true)
    expect(mockedApi.get).toHaveBeenCalledWith('/yaumiyah/stats')
    expect(mockedApi.get).toHaveBeenCalledWith('/yaumiyah/logs', { date: '2026-12-31' })
  })

  it('hides the button and tilawah prompt on a halangan date and never calls write APIs', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(
      makeLog({
        is_halangan: true,
        excluded_components: ['matsurat_am', 'matsurat_pm', 'tilawah'],
        editable: false,
        matsurat_am: null,
        matsurat_pm: null,
      }),
    )
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    expect(shortcut.isHalangan('pagi')).toBe(true)
    expect(shortcut.isHalangan('petang')).toBe(true)
    expect(shortcut.canShow('pagi')).toBe(false)
    expect(shortcut.canShow('petang')).toBe(false)

    const matsurat = await shortcut.recordMatsurat('pagi')
    expect(matsurat.ok).toBe(false)
    expect(matsurat.hidden).toBe(true)

    const tilawah = await shortcut.recordTilawah(2, 'pagi')
    expect(tilawah.ok).toBe(false)
    expect(tilawah.hidden).toBe(true)

    expect(mockedApi.patch).not.toHaveBeenCalled()
    expect(mockedApi.post).not.toHaveBeenCalled()
  })

  it('hides only the excluded matsurat session component', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(makeLog({ excluded_components: ['matsurat_am'] }))
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    expect(shortcut.isHalangan('pagi')).toBe(true)
    expect(shortcut.canShow('pagi')).toBe(false)
    expect(shortcut.isHalangan('petang')).toBe(false)
    expect(shortcut.canShow('petang')).toBe(true)
  })

  it('records Al-Ma\'tsurat once even on a double tap and marks it already recorded', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(makeLog())
    mockedApi.patch.mockResolvedValue({
      data: makeLog({ row_version: 3, matsurat_am: true }),
    })
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    const first = shortcut.recordMatsurat('pagi')
    const second = shortcut.recordMatsurat('pagi')
    const [resultA, resultB] = await Promise.all([first, second])

    expect(resultA.ok).toBe(true)
    expect(resultB.ok).toBe(true)
    expect(mockedApi.patch).toHaveBeenCalledTimes(1)
    expect(mockedApi.patch).toHaveBeenCalledWith('/yaumiyah/logs/2026-12-31', {
      row_version: 2,
      matsurat_am: true,
    })
    expect(shortcut.log?.row_version).toBe(3)
    expect(shortcut.alreadyRecorded('pagi')).toBe(true)
    expect(shortcut.submittingMatsurat).toBe(false)
    expect(shortcut.message).toContain("Al-Ma'tsurat pagi tercatat")

    mockedApi.patch.mockClear()
    const again = await shortcut.recordMatsurat('pagi')

    expect(again.ok).toBe(true)
    expect(again.already).toBe(true)
    expect(mockedApi.patch).not.toHaveBeenCalled()
  })

  it('reloads current data and returns a clear error on VERSION_CONFLICT', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(makeLog({ row_version: 5 }))
    mockedApi.patch.mockRejectedValue(
      new ApiError(409, { code: 'VERSION_CONFLICT', message: 'Konflik versi.' }),
    )
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')
    const result = await shortcut.recordMatsurat('pagi')

    expect(result.ok).toBe(false)
    expect(result.message).toContain('berubah di perangkat lain')
    expect(shortcut.error).toContain('berubah di perangkat lain')

    await vi.waitFor(() => {
      expect(mockedApi.get).toHaveBeenCalledTimes(4)
    })
  })

  it('reuses the same idempotency key on retry and a new key when the content changes', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(makeLog())
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    mockedApi.post.mockRejectedValueOnce(new Error('offline'))
    const failed = await shortcut.recordTilawah(2, 'pagi')

    expect(failed.ok).toBe(false)
    expect(failed.message).toContain('Tidak dapat terhubung')
    expect(mockedApi.post).toHaveBeenCalledTimes(1)

    const firstPayload = mockedApi.post.mock.calls[0][1]
    expect(mockedApi.post.mock.calls[0][0]).toBe('/yaumiyah/tilawah')
    expect(firstPayload).toMatchObject({
      log_date: '2026-12-31',
      pages: 2,
      source: 'quran',
    })
    expect(firstPayload.idempotency_key).toMatch(/^qrn07-20261231-pagi-[A-Za-z0-9]+$/)

    mockedApi.post.mockResolvedValueOnce({ data: { daily_total_pages: 2 } })
    const retried = await shortcut.recordTilawah(2, 'pagi')

    expect(retried.ok).toBe(true)
    expect(shortcut.message).toContain('total hari ini 2')
    expect(mockedApi.post).toHaveBeenCalledTimes(2)
    expect(mockedApi.post.mock.calls[1][1].idempotency_key).toBe(
      firstPayload.idempotency_key,
    )

    mockedApi.post.mockResolvedValueOnce({ data: { daily_total_pages: 5 } })
    const changed = await shortcut.recordTilawah(3, 'pagi')

    expect(changed.ok).toBe(true)
    expect(mockedApi.post).toHaveBeenCalledTimes(3)
    expect(mockedApi.post.mock.calls[2][1].pages).toBe(3)
    expect(mockedApi.post.mock.calls[2][1].idempotency_key).not.toBe(
      firstPayload.idempotency_key,
    )

    mockedApi.post.mockResolvedValueOnce({ data: { daily_total_pages: 6 } })
    const invalid = await shortcut.recordTilawah(-4, 'pagi')

    expect(invalid.ok).toBe(false)
    expect(invalid.message).toContain('1–999')
    expect(shortcut.error).toContain('1–999')
    expect(mockedApi.post).toHaveBeenCalledTimes(3)
  })

  it('sends only one tilawah request when the user double taps while saving', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(makeLog())
    let resolvePost: (value: unknown) => void = () => undefined
    mockedApi.post.mockImplementation(
      () =>
        new Promise((resolve) => {
          resolvePost = resolve
        }),
    )
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    const first = shortcut.recordTilawah(2, 'pagi')
    const second = shortcut.recordTilawah(2, 'pagi')

    expect(mockedApi.post).toHaveBeenCalledTimes(1)
    expect(shortcut.submittingTilawah).toBe(true)

    resolvePost({ data: { daily_total_pages: 2 } })
    const [resultA, resultB] = await Promise.all([first, second])

    expect(resultA.ok).toBe(true)
    expect(resultB.ok).toBe(true)
    expect(mockedApi.post).toHaveBeenCalledTimes(1)
    expect(mockedApi.post.mock.calls[0][1]).toEqual({
      log_date: '2026-12-31',
      pages: 2,
      source: 'quran',
      idempotency_key: expect.stringMatching(/^qrn07-20261231-pagi-[A-Za-z0-9]+$/),
    })
    expect(shortcut.submittingTilawah).toBe(false)
  })

  it('rejects tilawah for a halangan date returned by the server', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(makeLog())
    mockedApi.post.mockRejectedValue(
      new ApiError(422, {
        code: 'HALANGAN_COMPONENT_EXCLUDED',
        message: 'Komponen dikecualikan pada tanggal halangan.',
      }),
    )
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')
    const result = await shortcut.recordTilawah(1, 'pagi')

    expect(result.ok).toBe(false)
    expect(result.hidden).toBe(true)
    expect(shortcut.error).toContain('dikecualikan')
  })

  it('does not let an in-flight refreshLog repopulate state after reset', async () => {
    const auth = useAuthStore()
    auth.user = makeUser()
    installApi(makeLog())
    const shortcut = useYaumiyahShortcutStore()

    await shortcut.load('pagi')

    let resolveStats: (value: unknown) => void = () => undefined
    mockedApi.get.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          resolveStats = resolve
        }),
    )

    const refresh = shortcut.refreshLog()
    shortcut.reset()

    resolveStats({ data: { as_of: '2026-12-31', timezone: 'Asia/Jakarta' } })
    await refresh

    expect(shortcut.log).toBeNull()
    expect(shortcut.today).toBeNull()
    expect(shortcut.available).toBe(false)
    expect(shortcut.loaded).toBe(false)
  })
})
