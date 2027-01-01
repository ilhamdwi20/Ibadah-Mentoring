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
import { useYaumiyahStore } from './yaumiyahScreen'

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
  patch: ReturnType<typeof vi.fn>
}

function makeLog(overrides: Record<string, unknown> = {}) {
  return {
    log_date: '2026-12-31',
    row_version: 3,
    is_halangan: false,
    excluded_components: [] as string[],
    editable: true,
    jamaah: 3,
    qiyam: null,
    dhuha: 1,
    rawatib: null,
    matsurat_am: null,
    matsurat_pm: null,
    fasting: null,
    tilawah_pages: 2,
    ...overrides,
  }
}

function mockLogs(log: ReturnType<typeof makeLog>): void {
  mockedApi.get.mockImplementation(async (path: string) => {
    if (path === '/yaumiyah/logs') {
      return { data: [log], meta: { from: log.log_date, to: log.log_date } }
    }
    if (path === '/yaumiyah/targets') {
      return { data: { group_id: 1, cycle: 1, next_cycle_start: null, targets: { qiyam: 7 } } }
    }
    return { data: null }
  })
}

describe('useYaumiyahStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  it('memuat log, mengisi log default bila kosong', async () => {
    mockLogs(makeLog())
    const store = useYaumiyahStore()
    store.date = '2026-12-31'
    await store.loadLog()

    expect(store.log?.row_version).toBe(3)
    expect(store.valueFor('jamaah')).toBe(3)
    expect(store.tilawahPages).toBe(2)
    expect(store.loading).toBe(false)
  })

  it('tanggal di luar H / H-1 dipaksa ke hari ini', async () => {
    mockLogs(makeLog({ log_date: storeDate() }))
    const store = useYaumiyahStore()
    await store.setDate('2000-01-01')
    expect(store.date).toBe(store.today)
  })

  it('komponen dikecualikan tidak bisa diubah', async () => {
    mockLogs(makeLog({ is_halangan: true, excluded_components: ['qiyam'] }))
    const store = useYaumiyahStore()
    store.date = '2026-12-31'
    await store.loadLog()

    expect(store.isHalangan).toBe(true)
    expect(store.excluded).toContain('qiyam')

    await store.setValue('qiyam', 1)
    expect(mockedApi.patch).not.toHaveBeenCalled()
    expect(store.valueFor('qiyam')).toBeNull()
  })

  it('setValue mengirim PATCH dengan row_version dan menerapkan hasil server', async () => {
    mockLogs(makeLog())
    mockedApi.patch.mockResolvedValue({ data: makeLog({ row_version: 4, qiyam: 1 }) })

    const store = useYaumiyahStore()
    store.date = '2026-12-31'
    await store.loadLog()
    await store.setValue('qiyam', 1)

    expect(mockedApi.patch).toHaveBeenCalledWith('/yaumiyah/logs/2026-12-31', {
      row_version: 3,
      qiyam: 1,
    })
    expect(store.log?.row_version).toBe(4)
    expect(store.valueFor('qiyam')).toBe(1)
  })

  it('konflik 409 melakukan rollback lalu memuat ulang log', async () => {
    mockLogs(makeLog())
    mockedApi.patch.mockRejectedValue(
      new ApiError(409, { code: 'STALE_ROW_VERSION', message: 'Konflik', request_id: 'r1' }),
    )

    const store = useYaumiyahStore()
    store.date = '2026-12-31'
    await store.loadLog()
    await store.setValue('qiyam', 1)

    // Rollback: nilai kembali ke nilai server sebelum konflik.
    expect(store.valueFor('qiyam')).toBeNull()
    // Konflik memicu muat ulang log agar row_version selaras.
    expect(mockedApi.get).toHaveBeenCalledWith('/yaumiyah/logs', { date: '2026-12-31' })
    expect(store.saving).toBe(false)
  })

  it('targetFor memakai target server untuk komponen non-jamaah', async () => {
    mockLogs(makeLog())
    const store = useYaumiyahStore()
    await store.loadTargets()

    expect(store.targetFor('jamaah')).toBe(5)
    expect(store.targetFor('qiyam')).toBe(7)
    expect(store.targetFor('dhuha')).toBe(0)
  })

  it('reset mengosongkan state dan kembali ke hari ini', async () => {
    mockLogs(makeLog())
    const store = useYaumiyahStore()
    store.date = '2026-12-31'
    await store.loadLog()
    store.reset()

    expect(store.log).toBeNull()
    expect(store.date).toBe(store.today)
    expect(store.stats).toBeNull()
  })
})

function storeDate(): string {
  const now = new Date()
  const pad = (n: number): string => String(n).padStart(2, '0')
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
}
