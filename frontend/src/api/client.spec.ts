import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { ApiError, api, setBearerToken } from './client'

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
})
