/**
 * Klien REST untuk /api/v1 (PRD Bab 9).
 *
 * - Amplop sukses: `{ data, meta }`; gagal: `{ code, message, fields, request_id }`.
 * - Klien web mengautentikasi lewat cookie HttpOnly `ihm_session`, sehingga
 *   setiap permintaan tulis membawa header `X-CSRF-TOKEN` (SEC-04).
 * - Klien mobile memakai Bearer token; CSRF tidak berlaku karena header itu
 *   tidak pernah dikirim otomatis oleh browser.
 */

export interface ApiMeta {
  page?: number
  per_page?: number
  total?: number
  pages?: number
  [key: string]: unknown
}

export interface ApiSuccess<T> {
  data: T
  meta?: ApiMeta
}

export interface ApiErrorBody {
  code: string
  message: string
  fields?: Record<string, string[] | string>
  request_id?: string
  data?: unknown
}

export class ApiError extends Error {
  readonly code: string
  readonly status: number
  readonly fields: Record<string, string[] | string>
  readonly requestId?: string
  readonly data?: unknown

  constructor(status: number, body: ApiErrorBody) {
    super(body.message || 'Permintaan gagal.')
    this.name = 'ApiError'
    this.code = body.code || 'UNKNOWN'
    this.status = status
    this.fields = body.fields || {}
    this.requestId = body.request_id
    this.data = body.data
  }
}

const API_BASE = '/api/v1'
const CSRF_COOKIE = 'ihm_csrf'
const CSRF_HEADER = 'X-CSRF-TOKEN'

/** Bearer token hanya dipakai bila klien bukan browser (mis. aplikasi mobile). */
let bearerToken: string | null = null

export function setBearerToken(token: string | null): void {
  bearerToken = token
}

function readCookie(name: string): string | null {
  if (typeof document === 'undefined') return null

  const match = document.cookie
    .split('; ')
    .find((row) => row.startsWith(`${name}=`))

  return match ? decodeURIComponent(match.slice(name.length + 1)) : null
}

/**
 * Ambil token CSRF dari server bila belum ada di cookie.
 * Dipanggil sebelum permintaan tulis pertama.
 */
export async function ensureCsrfToken(): Promise<string> {
  const existing = readCookie(CSRF_COOKIE)
  if (existing) return existing

  const response = await fetch(`${API_BASE}/auth/csrf`, {
    credentials: 'include',
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    throw new ApiError(response.status, {
      code: 'CSRF_BOOTSTRAP_FAILED',
      message: 'Tidak dapat menyiapkan token keamanan.',
    })
  }

  const body = (await response.json()) as ApiSuccess<{ csrf_token: string }>
  return body.data.csrf_token
}

interface RequestOptions {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  body?: unknown
  query?: Record<string, string | number | boolean | undefined | null>
  signal?: AbortSignal
}

function buildUrl(path: string, query?: RequestOptions['query']): string {
  const url = `${API_BASE}${path}`

  if (!query) return url

  const params = new URLSearchParams()

  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined && value !== null && value !== '') {
      params.append(key, String(value))
    }
  }

  const qs = params.toString()
  return qs ? `${url}?${qs}` : url
}

export async function request<T>(path: string, options: RequestOptions = {}): Promise<ApiSuccess<T>> {
  const method = options.method ?? 'GET'
  const isWrite = method !== 'GET'
  const headers: Record<string, string> = { Accept: 'application/json' }

  if (options.body !== undefined) {
    headers['Content-Type'] = 'application/json'
  }

  if (bearerToken) {
    headers['Authorization'] = `Bearer ${bearerToken}`
  } else if (isWrite) {
    // Hanya klien berbasis cookie yang memerlukan token anti-CSRF.
    headers[CSRF_HEADER] = await ensureCsrfToken()
  }

  const response = await fetch(buildUrl(path, options.query), {
    method,
    headers,
    credentials: 'include',
    body: options.body === undefined ? undefined : JSON.stringify(options.body),
    signal: options.signal,
  })

  const text = await response.text()
  const parsed = text ? (JSON.parse(text) as unknown) : {}

  if (!response.ok) {
    throw new ApiError(response.status, parsed as ApiErrorBody)
  }

  return parsed as ApiSuccess<T>
}

export const api = {
  get: <T>(path: string, query?: RequestOptions['query']) => request<T>(path, { query }),
  post: <T>(path: string, body?: unknown) => request<T>(path, { method: 'POST', body }),
  put: <T>(path: string, body?: unknown) => request<T>(path, { method: 'PUT', body }),
  patch: <T>(path: string, body?: unknown) => request<T>(path, { method: 'PATCH', body }),
  delete: <T>(path: string) => request<T>(path, { method: 'DELETE' }),
}
