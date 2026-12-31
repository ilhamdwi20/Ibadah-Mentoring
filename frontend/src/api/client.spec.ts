import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { ApiError, api, setBearerToken, setUnauthorizedHandler } from './client'

/**
 * Klien REST: amplop sukses/gagal dan header anti-CSRF (SEC-04, PRD Bab 9).
 */
describe('api client', () => {
  const originalFetch = globalThis.fetch

  beforeEach(() => {
    document.cookie = 'ihm_csrf=test-csrf-token'
    setBearerToken(null)
  })

  afterEach(() => {
    globalThis.fetch = originalFetch
    setUnauthorizedHandler(null)
    vi.restoreAllMocks()
  })

  function mockFetch(status: number, body: unknown): ReturnType<typeof vi.fn> {
    const fn = vi.fn(async () => new Response(JSON.stringify(body), { status }))
    globalThis.fetch = fn as unknown as typeof fetch
    return fn
  }

  it('returns the data envelope', async () => {
    mockFetch(200, { data: { api_version: 'v1' } })

    const result = await api.get<{ api_version: string }>('/meta/version')

    expect(result.data.api_version).toBe('v1')
  })

  it('throws ApiError with code, status and fields', async () => {
    mockFetch(422, {
      code: 'VALIDATION_ERROR',
      message: 'Input tidak valid.',
      fields: { username: ['Username wajib diisi.'] },
      request_id: 'abc123',
    })

    await expect(api.post('/admin/users', {})).rejects.toMatchObject({
      code: 'VALIDATION_ERROR',
      status: 422,
      requestId: 'abc123',
    })
  })

  it('exposes the error as an ApiError instance', async () => {
    mockFetch(404, { code: 'NOT_FOUND', message: 'Tidak ditemukan.' })

    await expect(api.get('/admin/users/9')).rejects.toBeInstanceOf(ApiError)
  })

  it('sends the CSRF header on write requests', async () => {
    const fetchMock = mockFetch(200, { data: {} })

    await api.post('/me/consents', { type: 'privacy' })

    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    const headers = init.headers as Record<string, string>

    expect(headers['X-CSRF-TOKEN']).toBe('test-csrf-token')
    expect(init.credentials).toBe('include')
  })

  it('does not send a CSRF header on GET requests', async () => {
    const fetchMock = mockFetch(200, { data: {} })

    await api.get('/me')

    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    const headers = init.headers as Record<string, string>

    expect(headers['X-CSRF-TOKEN']).toBeUndefined()
  })

  it('uses a bearer token instead of CSRF when a mobile token is set', async () => {
    setBearerToken('mobile-token')
    const fetchMock = mockFetch(200, { data: {} })

    await api.post('/auth/login', {})

    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    const headers = init.headers as Record<string, string>

    expect(headers['Authorization']).toBe('Bearer mobile-token')
    expect(headers['X-CSRF-TOKEN']).toBeUndefined()
  })

  it('serialises the query string and skips empty values', async () => {
    const fetchMock = mockFetch(200, { data: [] })

    await api.get('/admin/users', { role: 'user', group_id: undefined, page: 2 })

    const [url] = fetchMock.mock.calls[0] as [string]
    expect(url).toBe('/api/v1/admin/users?role=user&page=2')
  })

  it('sends a JSON body with the right content type', async () => {
    const fetchMock = mockFetch(201, { data: {} })

    await api.post('/admin/users', { username: 'budi' })

    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    const headers = init.headers as Record<string, string>

    expect(headers['Content-Type']).toBe('application/json')
    expect(init.body).toBe('{"username":"budi"}')
  })

  it('handles a response with no body', async () => {
    globalThis.fetch = vi.fn(async () => new Response('', { status: 200 })) as unknown as typeof fetch

    const result = await api.post('/auth/logout')

    expect(result).toEqual({})
  })

  it('turns a non-JSON error page into an ApiError instead of SyntaxError', async () => {
    globalThis.fetch = vi.fn(
      async () => new Response('<html>Bad Gateway</html>', { status: 502 }),
    ) as unknown as typeof fetch

    await expect(api.get('/me')).rejects.toMatchObject({
      name: 'ApiError',
      status: 502,
      code: 'HTTP_502',
    })
  })

  it('refreshes the CSRF token once and retries a rejected write', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            code: 'CSRF_TOKEN_INVALID',
            message: 'Token tidak valid.',
          }),
          { status: 403 },
        ),
      )
      .mockResolvedValueOnce(
        new Response(JSON.stringify({ data: { csrf_token: 'fresh-token' } }), { status: 200 }),
      )
      .mockResolvedValueOnce(new Response(JSON.stringify({ data: { ok: true } }), { status: 200 }))
    globalThis.fetch = fetchMock as unknown as typeof fetch

    const result = await api.post<{ ok: boolean }>('/me/consents', { type: 'privacy' })

    expect(result.data.ok).toBe(true)
    expect(fetchMock).toHaveBeenCalledTimes(3)
    const retryHeaders = (fetchMock.mock.calls[2] as [string, RequestInit])[1]
      .headers as Record<string, string>
    expect(retryHeaders['X-CSRF-TOKEN']).toBe('fresh-token')
  })

  it('bootstraps CSRF once for parallel writes when no cookie exists yet', async () => {
    document.cookie = 'ihm_csrf=; expires=Thu, 01 Jan 1970 00:00:00 GMT'
    const fetchMock = vi.fn(async (url: string) => {
      if (url.endsWith('/auth/csrf')) {
        return new Response(JSON.stringify({ data: { csrf_token: 'shared-token' } }), {
          status: 200,
        })
      }

      return new Response(JSON.stringify({ data: {} }), { status: 200 })
    })
    globalThis.fetch = fetchMock as unknown as typeof fetch

    await Promise.all([api.post('/bookmarks', { surah: 1, ayah: 1 }), api.post('/bookmarks', { surah: 1, ayah: 2 })])

    const csrfCalls = fetchMock.mock.calls.filter(([url]) => String(url).endsWith('/auth/csrf'))
    expect(csrfCalls).toHaveLength(1)

    const writeCalls = fetchMock.mock.calls.filter(([url]) => String(url).endsWith('/bookmarks'))
    expect(writeCalls).toHaveLength(2)
    for (const call of writeCalls) {
      const headers = (call as unknown as [string, RequestInit])[1].headers as Record<
        string,
        string
      >
      expect(headers['X-CSRF-TOKEN']).toBe('shared-token')
    }
  })

  it('notifies the global 401 handler but not for a failed login attempt', async () => {
    const handler = vi.fn()
    setUnauthorizedHandler(handler)

    mockFetch(401, { code: 'UNAUTHENTICATED', message: 'Sesi berakhir.' })
    await expect(api.get('/me')).rejects.toBeInstanceOf(ApiError)
    expect(handler).toHaveBeenCalledTimes(1)

    handler.mockClear()
    mockFetch(401, { code: 'INVALID_CREDENTIALS', message: 'Salah.' })
    await expect(api.post('/auth/login', {})).rejects.toBeInstanceOf(ApiError)
    expect(handler).not.toHaveBeenCalled()
  })
})
