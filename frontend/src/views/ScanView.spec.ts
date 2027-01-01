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

import { api, ApiError } from '@/api/client'
import ScanView from './ScanView.vue'

const mockedApi = api as unknown as {
  post: ReturnType<typeof vi.fn>
}

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/izinkan-scan', name: 'scan', component: { template: '<div />' } },
      { path: '/', name: 'home', component: { template: '<div />' } },
      { path: '/ibadah/izin', name: 'izin', component: { template: '<div />' } },
    ],
  })
}

async function mountView() {
  const router = makeRouter()
  await router.push('/izinkan-scan')
  await router.isReady()

  const wrapper = mount(ScanView, { global: { plugins: [router] } })
  return { wrapper, router }
}

async function submitCode(wrapper: Awaited<ReturnType<typeof mountView>>['wrapper'], code: string) {
  await wrapper.find('#scan-manual').setValue(code)
  await wrapper.findAll('button').find((node) => node.text().includes('Kirim kode'))!.trigger('click')
  await flush()
}

async function flush(): Promise<void> {
  for (let i = 0; i < 8; i += 1) {
    await Promise.resolve()
  }
  await new Promise((resolve) => setTimeout(resolve, 0))
}

describe('ScanView (P7 Scan absensi)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  it('shows the camera permission card and the manual code fallback', async () => {
    const { wrapper } = await mountView()

    expect(wrapper.find('h1').text()).toBe('Scan QR kehadiran')
    expect(wrapper.text()).toContain('Aktifkan izin kamera')
    expect(wrapper.find('#scan-manual').exists()).toBe(true)
    expect(wrapper.text()).toContain('Ajukan izin atau sakit')
  })

  it('refuses to submit an empty code without calling the API', async () => {
    const { wrapper } = await mountView()

    await wrapper.findAll('button').find((node) => node.text().includes('Kirim kode'))!.trigger('click')
    await flush()

    expect(wrapper.find('[role="alert"]').text()).toContain('Kode QR wajib diisi.')
    expect(mockedApi.post).not.toHaveBeenCalled()
  })

  it('records attendance and shows the Hadir status', async () => {
    mockedApi.post.mockResolvedValueOnce({
      data: { id: 1, session_id: 12, status: 'hadir', is_late: false, is_flagged: false },
    })
    const { wrapper } = await mountView()

    await submitCode(wrapper, '  IHM1.12.a1b2c3d4e5f6  ')

    expect(mockedApi.post).toHaveBeenCalledWith('/mentoring/scan', { qr: 'IHM1.12.a1b2c3d4e5f6' })
    expect(wrapper.find('[role="status"]').text()).toContain('Berhasil: Hadir')
    expect(wrapper.text()).toContain('Sesi #12 tercatat.')
  })

  it('appends the late and flagged notes from the server', async () => {
    mockedApi.post.mockResolvedValueOnce({
      data: { id: 1, session_id: 12, status: 'hadir', is_late: true, is_flagged: true, already_recorded: true },
    })
    const { wrapper } = await mountView()

    await submitCode(wrapper, 'IHM1.12.a1b2c3d4e5f6')

    const status = wrapper.find('[role="status"]').text()
    expect(status).toContain('Hadir · Terlambat · Perangkat sama terdeteksi')
    expect(status).toContain('Scan ulang tidak menggandakan kehadiran.')
  })

  it('explains an expired QR and offers Coba lagi', async () => {
    mockedApi.post.mockRejectedValueOnce(
      new ApiError(422, { code: 'INVALID_QR', message: 'QR tidak valid.' }),
    )
    const { wrapper } = await mountView()

    await submitCode(wrapper, 'IHM1.12.kedaluwarsa')

    const state = wrapper.find('[data-testid="state"]')
    expect(state.attributes('data-state')).toBe('error')
    expect(state.text()).toContain('QR kedaluwarsa atau tidak valid.')

    await state.find('button').trigger('click')
    await flush()

    expect(wrapper.find('[data-testid="state"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Aktifkan izin kamera')
  })

  it('explains a locked attendance record', async () => {
    mockedApi.post.mockRejectedValueOnce(
      new ApiError(409, { code: 'ATTENDANCE_LOCKED', message: 'Terkunci.' }),
    )
    const { wrapper } = await mountView()

    await submitCode(wrapper, 'IHM1.12.a1b2c3d4e5f6')

    expect(wrapper.find('[data-testid="state"]').text()).toContain(
      'Status kehadiran Anda sudah dikunci pembina.',
    )
  })
})
