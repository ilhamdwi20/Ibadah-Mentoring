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
let csrfRequest: Promise<string> | null = null
let unauthorizedHandler: (() => void) | null = null

export function setBearerToken(token: string | null): void {
  bearerToken = token
}

/**
 * Daftarkan penanganan global 401 (sesi dicabut/di-reset/dinonaktifkan).
 * Mengembalikan `null` untuk melepas handler.
 */
export function setUnauthorizedHandler(handler: (() => void) | null): void {
  unauthorizedHandler = handler
}

function readCookie(name: string): string | null {
  if (typeof document === 'undefined') return null

  const match = document.cookie
    .split('; ')
    .find((row) => row.startsWith(`${name}=`))

  if (!match) return null

  try {
    return decodeURIComponent(match.slice(name.length + 1))
  } catch {
    return null
  }
}

function parseJsonText(text: string): unknown | null {
  if (!text) return {}

  try {
    return JSON.parse(text) as unknown
  } catch {
    return null
  }
}

function csrfErrorMessage(status: number): ApiError {
  return new ApiError(status, {
    code: 'CSRF_BOOTSTRAP_FAILED',
    message: 'Tidak dapat menyiapkan token keamanan.',
  })
}

/**
 * Ambil token CSRF baru dari server. Single-flight: beberapa permintaan tulis
 * pertama yang berjalan bersamaan berbagi satu bootstrap, sehingga header
 * selalu cocok dengan cookie terakhir.
 */
function requestCsrfToken(): Promise<string> {
  if (csrfRequest) return csrfRequest

  csrfRequest = (async () => {
    const response = await fetch(`${API_BASE}/auth/csrf`, {
      credentials: 'include',
      headers: { Accept: 'application/json' },
    })

    const parsed = parseJsonText(await response.text())

    if (!response.ok) throw csrfErrorMessage(response.status)

    const token = (parsed as Partial<ApiSuccess<{ csrf_token: string }>> | null)?.data?.csrf_token

    if (typeof token !== 'string' || token === '') throw csrfErrorMessage(response.status)

    return token
  })().finally(() => {
    csrfRequest = null
  })

  return csrfRequest
}

/**
 * Ambil token CSRF dari server bila belum ada di cookie.
 * Dipanggil sebelum permintaan tulis pertama.
 */
export async function ensureCsrfToken(): Promise<string> {
  const existing = readCookie(CSRF_COOKIE)
  if (existing) return existing

  return requestCsrfToken()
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

const AUTH_HANDLER_SKIP = new Set(['/auth/login', '/auth/logout', '/auth/csrf'])

async function performRequest<T>(
  path: string,
  options: RequestOptions,
  allowCsrfRetry: boolean,
  csrfOverride: string | null = null,
): Promise<ApiSuccess<T>> {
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
    headers[CSRF_HEADER] = csrfOverride ?? (await ensureCsrfToken())
  }

  const response = await fetch(buildUrl(path, options.query), {
    method,
    headers,
    credentials: 'include',
    body: options.body === undefined ? undefined : JSON.stringify(options.body),
    signal: options.signal,
  })

  const text = await response.text()
  const parsed = parseJsonText(text)

  if (!response.ok) {
    const body =
      parsed !== null && typeof parsed === 'object'
        ? (parsed as ApiErrorBody)
        : {
            code: `HTTP_${response.status}`,
            message:
              response.status >= 500
                ? 'Server sedang bermasalah. Coba lagi beberapa saat.'
                : 'Permintaan gagal.',
          }

    const error = new ApiError(response.status, body)

    // Token CSRF dapat kedaluwarsa saat tab lama dibuka kembali. Perbarui
    // token sekali lalu ulangi permintaan yang sama.
    if (
      !bearerToken &&
      allowCsrfRetry &&
      response.status === 403 &&
      (error.code === 'CSRF_TOKEN_INVALID' || error.code === 'CSRF_TOKEN_MISSING')
    ) {
      const freshToken = await requestCsrfToken()

      return performRequest<T>(path, options, false, freshToken)
    }

    if (response.status === 401 && !AUTH_HANDLER_SKIP.has(path)) {
      try {
        unauthorizedHandler?.()
      } catch {
        // Penanganan sesi tidak boleh menutupi galat API asli.
      }
    }

    throw error
  }

  if (parsed === null) {
    throw new ApiError(response.status, {
      code: 'INVALID_RESPONSE',
      message: 'Respons server tidak valid. Coba lagi.',
    })
  }

  return parsed as ApiSuccess<T>
}

export async function request<T>(path: string, options: RequestOptions = {}): Promise<ApiSuccess<T>> {
  return performRequest<T>(path, options, true)
}

export const api = {
  get: <T>(path: string, query?: RequestOptions['query']) => request<T>(path, { query }),
  post: <T>(path: string, body?: unknown) => request<T>(path, { method: 'POST', body }),
  put: <T>(path: string, body?: unknown) => request<T>(path, { method: 'PUT', body }),
  patch: <T>(path: string, body?: unknown) => request<T>(path, { method: 'PATCH', body }),
  delete: <T>(path: string) => request<T>(path, { method: 'DELETE' }),
}
