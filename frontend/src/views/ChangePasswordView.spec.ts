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
import ChangePasswordView from './ChangePasswordView.vue'

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
  post: ReturnType<typeof vi.fn>
}

const user = {
  id: 7,
  username: 'budi',
  name: 'Budi Santoso',
  role: 'user' as const,
  gender: 'L' as const,
  must_change_password: true,
  pending_group_id: 17,
  planned_join_date: '2026-12-25',
  deactivated_at: null,
  created_at: '2027-01-01 00:00:00',
  updated_at: '2027-01-01 00:00:00',
}

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/ganti-password', name: 'change-password', component: { template: '<div />' } },
      { path: '/masuk', name: 'login', component: { template: '<div />' } },
      { path: '/privasi', name: 'privacy', component: { template: '<div />' } },
    ],
  })
}

async function mountView() {
  const router = makeRouter()
  await router.push('/ganti-password')
  await router.isReady()

  const wrapper = mount(ChangePasswordView, { global: { plugins: [router] } })
  await flush()

  return { wrapper, router }
}

async function flush(): Promise<void> {
  for (let i = 0; i < 8; i += 1) {
    await Promise.resolve()
  }
  await new Promise((resolve) => setTimeout(resolve, 0))
}

function mockNotice() {
  mockedApi.get.mockResolvedValue({
    data: {
      version: '1.0',
      body: 'Data yang disimpan: identitas, kehadiran, yaumiyah.',
      is_material: true,
      published_at: '2027-01-01 00:00:00',
    },
  })
}

describe('ChangePasswordView (P1 Aktivasi akun)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    localStorage.clear()

    const auth = useAuthStore()
    auth.user = user
    auth.consents = { privacy: false, halangan: false, exact_percentage: false }
    auth.privacyNoticeVersion = '1.0'
  })

  it('renders the activation form and privacy card', async () => {
    mockNotice()
    const { wrapper } = await mountView()

    expect(wrapper.find('h1').text()).toBe('Aktivasi akun')
    expect(wrapper.find('#current').exists()).toBe(true)
    expect(wrapper.find('#new').exists()).toBe(true)
    expect(wrapper.find('#confirm').exists()).toBe(true)
    expect(wrapper.find('#agree-privacy').exists()).toBe(true)
    expect(wrapper.text()).toContain('Pemberitahuan privasi')
    expect(wrapper.text()).toContain('Sudah aktivasi? Masuk di sini.')
  })

  it('rejects a password shorter than eight characters', async () => {
    mockNotice()
    const { wrapper } = await mountView()

    await wrapper.find('#current').setValue('temp123')
    await wrapper.find('#new').setValue('short')
    await wrapper.find('#confirm').setValue('short')
    await wrapper.find('form').trigger('submit')
    await flush()

    expect(wrapper.find('[role="alert"]').text()).toContain('Password baru minimal 8 karakter.')
    expect(mockedApi.post).not.toHaveBeenCalledWith('/auth/change-password', expect.anything())
  })

  it('rejects a mismatched confirmation', async () => {
    mockNotice()
    const { wrapper } = await mountView()

    await wrapper.find('#current').setValue('temp123')
    await wrapper.find('#new').setValue('password-baru')
    await wrapper.find('#confirm').setValue('password-lain')
    await wrapper.find('form').trigger('submit')
    await flush()

    expect(wrapper.find('[role="alert"]').text()).toContain('Konfirmasi password tidak sama.')
  })

  it('changes the password and returns to the login screen', async () => {
    mockNotice()
    mockedApi.post.mockImplementation(async (path: string) => {
      if (path === '/auth/change-password') return { data: { changed: true } }
      if (path === '/auth/logout') return { data: { logged_out: true } }
      return { data: null }
    })

    const { wrapper, router } = await mountView()

    await wrapper.find('#current').setValue('temp123')
    await wrapper.find('#new').setValue('password-baru')
    await wrapper.find('#confirm').setValue('password-baru')
    await wrapper.find('form').trigger('submit')
    await flush()

    expect(mockedApi.post).toHaveBeenCalledWith('/auth/change-password', {
      current_password: 'temp123',
      new_password: 'password-baru',
    })
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('requires the consent checkbox before saving privacy consent', async () => {
    mockNotice()
    const { wrapper } = await mountView()

    const saveConsent = wrapper
      .findAll('button')
      .find((node) => node.text().includes('Simpan dan lanjutkan'))!

    expect(saveConsent.attributes('disabled')).toBeDefined()

    await wrapper.find('#agree-privacy').setValue(true)
    await saveConsent.trigger('click')
    await flush()

    expect(mockedApi.post).toHaveBeenCalledWith('/me/consents', expect.objectContaining({ type: 'privacy' }))
  })
})
