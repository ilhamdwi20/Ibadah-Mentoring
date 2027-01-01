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
import LoginView from './LoginView.vue'

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
  post: ReturnType<typeof vi.fn>
}

function makeUser(overrides: Record<string, unknown> = {}) {
  return {
    id: 7,
    username: 'budi',
    name: 'Budi Santoso',
    role: 'user',
    gender: 'L',
    must_change_password: false,
    pending_group_id: null,
    planned_join_date: null,
    deactivated_at: null,
    created_at: '2027-01-01 00:00:00',
    updated_at: '2027-01-01 00:00:00',
    ...overrides,
  }
}

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/masuk', name: 'login', component: { template: '<div />' } },
      { path: '/ganti-password', name: 'change-password', component: { template: '<div />' } },
      { path: '/ibadah', name: 'ibadah', component: { template: '<div />' } },
      { path: '/', name: 'home', component: { template: '<div />' } },
    ],
  })
}

async function mountLogin(query = '') {
  const router = makeRouter()
  await router.push(`/masuk${query}`)
  await router.isReady()

  const wrapper = mount(LoginView, {
    global: { plugins: [router] },
  })

  return { wrapper, router }
}

/** Login sukses: POST /auth/login lalu GET /me. */
function mockSuccessfulLogin(overrides: Record<string, unknown> = {}) {
  mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(overrides), token: null } })
  mockedApi.get.mockResolvedValueOnce({
    data: {
      user: makeUser(overrides),
      consents: { privacy: true, halangan: false, exact_percentage: false },
      privacy_notice_version: '1.0',
    },
  })
}

async function submit(wrapper: Awaited<ReturnType<typeof mountLogin>>['wrapper'], username: string, password: string) {
  await wrapper.find('#username').setValue(username)
  await wrapper.find('#password').setValue(password)
  await wrapper.find('form').trigger('submit')
  await flush()
}

async function flush(): Promise<void> {
  for (let i = 0; i < 6; i += 1) {
    await Promise.resolve()
  }
  await new Promise((resolve) => setTimeout(resolve, 0))
}

describe('LoginView (P0 Masuk)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    localStorage.clear()
  })

  it('renders the Figma hero, form, and guest shortcut', async () => {
    const { wrapper } = await mountLogin()

    expect(wrapper.find('h1').text()).toContain('Tenang beribadah,')
    expect(wrapper.find('#username').exists()).toBe(true)
    expect(wrapper.find('#password').exists()).toBe(true)
    expect(wrapper.text()).toContain('Lupa password? Minta pembina mereset akun.')
    expect(wrapper.text()).toContain("Baca Qur'an, dzikir, dan jadwal shalat")
  })

  it('toggles password visibility without changing the field value', async () => {
    const { wrapper } = await mountLogin()

    expect(wrapper.find('#password').attributes('type')).toBe('password')
    await wrapper.find('.login__pw-toggle').trigger('click')
    expect(wrapper.find('#password').attributes('type')).toBe('text')

    await wrapper.find('.login__pw-toggle').trigger('click')
    expect(wrapper.find('#password').attributes('type')).toBe('password')
  })

  it('trims the username, logs in, and navigates to the next path', async () => {
    mockSuccessfulLogin()
    const { wrapper, router } = await mountLogin('?next=/ibadah')

    await submit(wrapper, '  budi  ', 'rahasia123')

    expect(mockedApi.post).toHaveBeenCalledWith('/auth/login', {
      username: 'budi',
      password: 'rahasia123',
      client: 'web',
    })
    expect(router.currentRoute.value.fullPath).toBe('/ibadah')
  })

  it('sends users who must change password to the activation screen', async () => {
    mockSuccessfulLogin({ must_change_password: true })
    const { wrapper, router } = await mountLogin('?next=/ibadah')

    await submit(wrapper, 'budi', 'rahasia123')

    expect(router.currentRoute.value.name).toBe('change-password')
  })

  it('shows the server error and stays on the login screen when login fails', async () => {
    mockedApi.post.mockRejectedValueOnce(
      new ApiError(401, { code: 'INVALID_CREDENTIALS', message: 'Username atau password salah.' }),
    )
    const { wrapper, router } = await mountLogin()

    await submit(wrapper, 'budi', 'salah')

    expect(wrapper.find('[role="alert"]').text()).toContain('Username atau password salah.')
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('lets guests continue to the public worship screens', async () => {
    const { wrapper, router } = await mountLogin()

    const guestButton = wrapper
      .findAll('button')
      .find((node) => node.text().includes("Baca Qur'an"))

    await guestButton!.trigger('click')
    await flush()

    expect(router.currentRoute.value.name).toBe('ibadah')
  })
})
