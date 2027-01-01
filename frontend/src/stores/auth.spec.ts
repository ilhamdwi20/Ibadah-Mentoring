import { describe, it, expect, vi, beforeEach } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { useAuthStore, describeError, LOGOUT_PENDING_KEY } from './auth'
import { ApiError } from '@/api/client'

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

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
  post: ReturnType<typeof vi.fn>
  delete: ReturnType<typeof vi.fn>
}

function makeUser(overrides: Record<string, unknown> = {}) {
  return {
    id: 2,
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

describe('auth store', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    localStorage.clear()
  })

  it('starts unauthenticated', () => {
    const auth = useAuthStore()

    expect(auth.isAuthenticated).toBe(false)
    expect(auth.user).toBeNull()
  })

  it('marks a new account as needing a password change (FR-AUTH-03)', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser({ must_change_password: true }), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser({ must_change_password: true }),
        consents: { privacy: false, halangan: false, exact_percentage: false },
        privacy_notice_version: null,
      },
    })

    const auth = useAuthStore()
    const ok = await auth.login('budi', 'temporary-123')

    expect(ok).toBe(true)
    expect(auth.needsPasswordChange).toBe(true)
  })

  it('clears the password flag after a successful login', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')

    expect(auth.needsPasswordChange).toBe(false)
    expect(auth.isAuthenticated).toBe(true)
    expect(auth.consents?.privacy).toBe(true)
  })

  it('surfaces a friendly message when login is throttled (FR-AUTH-02)', async () => {
    mockedApi.post.mockRejectedValueOnce(
      new ApiError(429, { code: 'TOO_MANY_ATTEMPTS', message: 'Terlalu sering.' }),
    )

    const auth = useAuthStore()
    const ok = await auth.login('budi', 'wrong')

    expect(ok).toBe(false)
    expect(auth.error).toContain('15 menit')
  })

  it('keeps the user signed out when login fails', async () => {
    mockedApi.post.mockRejectedValueOnce(
      new ApiError(401, { code: 'INVALID_CREDENTIALS', message: 'Username atau password salah.' }),
    )

    const auth = useAuthStore()
    await auth.login('budi', 'wrong')

    expect(auth.isAuthenticated).toBe(false)
  })

  it('clears local state on logout even if the request fails', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')

    mockedApi.post.mockRejectedValueOnce(new Error('network'))

    await auth.logout()

    expect(auth.isAuthenticated).toBe(false)
    expect(auth.user).toBeNull()
  })

  it('clears local offline data on logout even if the request fails (SEC-10)', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')

    localStorage.setItem('ihm.prefs', '{"darkMode":true}')
    localStorage.setItem('ihm.tasbih', '{"counts":{"1":3}}')
    localStorage.setItem('data-aplikasi-lain', 'tetap')

    mockedApi.post.mockRejectedValueOnce(new Error('network'))

    await auth.logout()

    expect(auth.isAuthenticated).toBe(false)
    expect(localStorage.getItem('ihm.prefs')).toBeNull()
    expect(localStorage.getItem('ihm.tasbih')).toBeNull()
    expect(localStorage.getItem('data-aplikasi-lain')).toBe('tetap')
    localStorage.removeItem('data-aplikasi-lain')
  })

  it('does not restore the old session after a failed offline logout (FR-AUTH-02)', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')

    mockedApi.post.mockRejectedValueOnce(new Error('network'))
    await auth.logout()

    expect(localStorage.getItem(LOGOUT_PENDING_KEY)).toBe('1')

    // Simulasikan aplikasi dibuka ulang saat online: logout tertunda
    // diselesaikan lebih dulu dan /me tidak dipanggil.
    setActivePinia(createPinia())
    mockedApi.get.mockClear()
    mockedApi.post.mockClear()
    mockedApi.post.mockResolvedValueOnce({ data: { logged_out: true } })

    const fresh = useAuthStore()
    await fresh.restore()

    expect(mockedApi.post).toHaveBeenCalledWith('/auth/logout')
    expect(mockedApi.get).not.toHaveBeenCalled()
    expect(fresh.isAuthenticated).toBe(false)
    expect(localStorage.getItem(LOGOUT_PENDING_KEY)).toBeNull()
  })

  it('waits for an in-flight restore instead of resolving with a null user', async () => {
    // Regresi: App.vue dan penjaga router sama-sama memanggil restore() saat
    // aplikasi dibuka. Pemanggil kedua dulu langsung lanjut dengan user null
    // sehingga rute privat dialihkan ke layar masuk walau sesi masih sah.
    let resolveMe: ((value: unknown) => void) | null = null
    mockedApi.get.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          resolveMe = resolve
        }),
    )

    const auth = useAuthStore()
    const first = auth.restore()
    const second = auth.restore()

    expect(auth.isAuthenticated).toBe(false)
    resolveMe!({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    await Promise.all([first, second])

    expect(auth.isAuthenticated).toBe(true)
    expect(auth.user?.username).toBe('budi')
    expect(mockedApi.get).toHaveBeenCalledTimes(1)
  })

  it('stays signed out while a pending logout still cannot reach the server', async () => {
    localStorage.setItem(LOGOUT_PENDING_KEY, '1')
    mockedApi.post.mockRejectedValueOnce(new Error('offline'))
    const auth = useAuthStore()

    await auth.restore()

    expect(mockedApi.post).toHaveBeenCalledWith('/auth/logout')
    expect(mockedApi.get).not.toHaveBeenCalled()
    expect(auth.isAuthenticated).toBe(false)
    expect(localStorage.getItem(LOGOUT_PENDING_KEY)).toBe('1')
  })

  it('clears the pending logout flag after a successful login', async () => {
    localStorage.setItem(LOGOUT_PENDING_KEY, '1')
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')

    expect(auth.isAuthenticated).toBe(true)
    expect(localStorage.getItem(LOGOUT_PENDING_KEY)).toBeNull()
  })

  it('clears local state and data when the server rejects the session with 401', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')
    localStorage.setItem('ihm.prefs', '{}')

    await auth.expireSession()

    expect(auth.isAuthenticated).toBe(false)
    expect(auth.error).toContain('Sesi berakhir')
    expect(localStorage.getItem('ihm.prefs')).toBeNull()
  })

  it('ends the local session after a password change (tokens are revoked)', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: false, halangan: false, exact_percentage: false },
        privacy_notice_version: null,
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')

    mockedApi.post.mockResolvedValueOnce({ data: { password_changed: true } })
    mockedApi.post.mockResolvedValueOnce({ data: { logged_out: true } })

    const ok = await auth.changePassword('password123', 'new-password-123')

    expect(ok).toBe(true)
    expect(auth.isAuthenticated).toBe(false)
  })

  it('grants a consent and refreshes the state', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: false, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')

    mockedApi.post.mockResolvedValueOnce({ data: { type: 'privacy', granted: true } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const ok = await auth.grantConsent('privacy')

    expect(ok).toBe(true)
    expect(auth.consents?.privacy).toBe(true)
  })

  it('ends the local session after revoking privacy consent (BR-20)', async () => {
    mockedApi.post.mockResolvedValueOnce({ data: { user: makeUser(), token: null } })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser(),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('budi', 'password123')

    mockedApi.delete.mockResolvedValueOnce({ data: { type: 'privacy', revoked: true } })

    const ok = await auth.revokeConsent('privacy')

    expect(ok).toBe(true)
    expect(auth.isAuthenticated).toBe(false)
    expect(auth.error).toContain('dinonaktifkan')
    // Server mencabut semua token; /me tidak dipanggil lagi setelah revoke.
    expect(mockedApi.get).toHaveBeenCalledTimes(1)
  })

  it('exposes admin flags from the role', async () => {
    mockedApi.post.mockResolvedValueOnce({
      data: { user: makeUser({ role: 'admin' }), token: null },
    })
    mockedApi.get.mockResolvedValueOnce({
      data: {
        user: makeUser({ role: 'admin' }),
        consents: { privacy: true, halangan: false, exact_percentage: false },
        privacy_notice_version: '1.0',
      },
    })

    const auth = useAuthStore()
    await auth.login('pembina', 'password123')

    expect(auth.isAdmin).toBe(true)
    expect(auth.isSuperAdmin).toBe(false)
  })
})

describe('describeError', () => {
  it('translates the throttled code', () => {
    expect(describeError(new ApiError(429, { code: 'TOO_MANY_ATTEMPTS', message: 'x' }))).toContain('15 menit')
  })

  it('translates an expired temporary password', () => {
    expect(describeError(new ApiError(401, { code: 'TEMP_PASSWORD_EXPIRED', message: 'x' }))).toContain('kedaluwarsa')
  })

  it('falls back to the server message', () => {
    expect(describeError(new ApiError(422, { code: 'VALIDATION_ERROR', message: 'Data tidak valid.' }))).toBe(
      'Data tidak valid.',
    )
  })

  it('handles a non-API error', () => {
    expect(describeError(new Error('boom'))).toContain('Tidak dapat terhubung')
  })
})
