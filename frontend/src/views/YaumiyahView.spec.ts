import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mount } from '@vue/test-utils'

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

import { api } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import YaumiyahView from './YaumiyahView.vue'

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
  patch: ReturnType<typeof vi.fn>
}

const user = {
  id: 7,
  username: 'budi',
  name: 'Budi Santoso',
  role: 'user' as const,
  gender: 'L' as const,
  must_change_password: false,
  pending_group_id: null,
  planned_join_date: null,
  deactivated_at: null,
  created_at: '2027-01-01 00:00:00',
  updated_at: '2027-01-01 00:00:00',
}

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/ibadah/yaumiyah', name: 'yaumiyah', component: { template: '<div />' } },
      { path: '/ibadah/rekap', name: 'rekap', component: { template: '<div />' } },
      { path: '/ibadah/target', name: 'target', component: { template: '<div />' } },
      { path: '/', name: 'home', component: { template: '<div />' } },
    ],
  })
}

function makeLog(overrides: Record<string, unknown> = {}) {
  return {
    log_date: '2027-01-01',
    row_version: 3,
    is_halangan: false,
    excluded_components: [] as string[],
    editable: true,
    jamaah: 1,
    qiyam: null,
    dhuha: null,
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
    if (path === '/yaumiyah/halangan') {
      return { data: [] }
    }
    return { data: null }
  })
}

async function mountView(log = makeLog()) {
  mockLogs(log)

  const router = makeRouter()
  await router.push('/ibadah/yaumiyah')
  await router.isReady()

  const wrapper = mount(YaumiyahView, { global: { plugins: [router] } })
  await flush()

  return { wrapper, router }
}

async function flush(): Promise<void> {
  for (let i = 0; i < 8; i += 1) {
    await Promise.resolve()
  }
  await new Promise((resolve) => setTimeout(resolve, 0))
  await Promise.resolve()
}

describe('YaumiyahView (P3)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    localStorage.clear()

    const auth = useAuthStore()
    auth.user = user
    auth.consents = { privacy: true, halangan: true, exact_percentage: false }
  })

  it('renders the eight components with steppers and tilawah row', async () => {
    const { wrapper } = await mountView()

    expect(wrapper.find('h1').text()).toBe('Yaumiyah')
    expect(wrapper.text()).toContain('Shalat berjamaah')
    expect(wrapper.text()).toContain('Qiyamul lail')
    expect(wrapper.text()).toContain('Tilawah (halaman)')
    expect(wrapper.text()).toContain('2 halaman')
    expect(wrapper.findAll('[aria-label^="Tambah "]').length).toBeGreaterThan(0)
    expect(wrapper.text()).toContain('Lihat rekap pekanan')
    expect(wrapper.text()).toContain('Atur target pekanan')
  })

  it('shows the today/yesterday segmented control with today active', async () => {
    const { wrapper } = await mountView()

    const buttons = wrapper.findAll('.segmented__item')
    expect(buttons.map((b) => b.text())).toEqual(['Hari ini', 'Kemarin'])
    expect(buttons[0].attributes('aria-pressed')).toBe('true')
    expect(buttons[1].attributes('aria-pressed')).toBe('false')
  })

  it('sends a PATCH with row_version when the + stepper is pressed', async () => {
    mockedApi.patch.mockResolvedValue({ data: makeLog({ jamaah: 2, row_version: 4 }) })
    const { wrapper } = await mountView()

    const plus = wrapper.find('[aria-label="Tambah Shalat berjamaah"]')
    await plus.trigger('click')
    await flush()

    expect(mockedApi.patch).toHaveBeenCalledWith('/yaumiyah/logs/2027-01-01', {
      row_version: 3,
      jamaah: 2,
    })
  })

  it('shows the halangan card and excluded chips on a halangan date', async () => {
    const { wrapper } = await mountView(
      makeLog({ is_halangan: true, excluded_components: ['qiyam', 'dhuha'] }),
    )

    expect(wrapper.text()).toContain('Mode halangan aktif')
    expect(wrapper.text()).toContain('Dikecualikan')
    expect(wrapper.find('[aria-label="Tambah Qiyamul lail"]').exists()).toBe(false)
  })

  it('shows the loading skeleton while the log is being fetched', async () => {
    let resolveLogs: ((value: unknown) => void) | undefined

    mockedApi.get.mockImplementation((path: string) => {
      if (path === '/yaumiyah/logs') {
        return new Promise((resolve) => {
          resolveLogs = resolve
        })
      }
      return Promise.resolve({ data: [] })
    })

    const router = makeRouter()
    await router.push('/ibadah/yaumiyah')
    await router.isReady()

    const wrapper = mount(YaumiyahView, { global: { plugins: [router] } })
    await flush()

    expect(wrapper.find('.state--loading').exists()).toBe(true)

    resolveLogs?.({ data: [makeLog()], meta: { from: '2027-01-01', to: '2027-01-01' } })
    await flush()

    expect(wrapper.find('.state--loading').exists()).toBe(false)
    expect(wrapper.text()).toContain('Shalat berjamaah')
  })

  it('shows the error state and reloads when Coba lagi is pressed', async () => {
    mockedApi.get.mockRejectedValue(new Error('network down'))

    const router = makeRouter()
    await router.push('/ibadah/yaumiyah')
    await router.isReady()

    const wrapper = mount(YaumiyahView, { global: { plugins: [router] } })
    await flush()

    const alert = wrapper.find('[data-testid="state"]')
    expect(alert.attributes('data-state')).toBe('error')

    mockedApi.get.mockClear()
    mockedApi.get.mockImplementation(async (path: string) => {
      if (path === '/yaumiyah/logs') {
        return { data: [makeLog()], meta: { from: '2027-01-01', to: '2027-01-01' } }
      }
      return { data: [] }
    })

    const retry = wrapper.findAll('button').find((node) => node.text() === 'Coba lagi')
    await retry!.trigger('click')
    await flush()

    expect(mockedApi.get).toHaveBeenCalledWith('/yaumiyah/logs', { date: expect.any(String) })
    expect(wrapper.find('.state--loading').exists()).toBe(false)
  })
})
