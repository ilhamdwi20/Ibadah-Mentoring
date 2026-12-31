/**
 * Pembantu pintasan "Catat ke Yaumiyah" (FR-QRN-07).
 */

export type MatsuratSession = 'pagi' | 'petang'
export type MatsuratComponent = 'matsurat_am' | 'matsurat_pm'

export function componentForSession(session: MatsuratSession): MatsuratComponent {
  return session === 'pagi' ? 'matsurat_am' : 'matsurat_pm'
}

export function componentLabel(component: MatsuratComponent): string {
  return component === 'matsurat_am' ? "Al-Ma'tsurat pagi" : "Al-Ma'tsurat petang"
}

/**
 * Jumlah halaman tilawah tidak pernah negatif atau pecahan.
 * Nilai kosong/tidak sah menjadi 1 halaman; batas atas 999 (server tetap
 * memeriksa batas mushaf harian).
 */
export function normalizePages(raw: unknown): number {
  const parsed = typeof raw === 'number' ? raw : Number.parseInt(String(raw ?? ''), 10)

  if (!Number.isFinite(parsed)) return 1

  return Math.max(1, Math.min(999, Math.trunc(parsed)))
}

/** Kunci idempotensi unik per upaya pencatatan (1-64 karakter yang diizinkan). */
export function newIdempotencyKey(date: string, session: MatsuratSession, entropy = ''): string {
  const compact = date.replace(/-/g, '')
  const suffix =
    entropy.replace(/[^A-Za-z0-9]/g, '').slice(0, 16) ||
    Math.random().toString(36).slice(2, 10) ||
    'x'

  return `qrn07-${compact}-${session}-${suffix}`.slice(0, 64)
}
