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
 * Jumlah halaman tilawah harus bilangan bulat 1–999.
 * Nilai kosong, nol, negatif, pecahan, atau di luar batas ditolak (null) agar
 * pengguna mendapat pesan validasi, bukan dikoreksi diam-diam menjadi 1/999.
 */
export function normalizePages(raw: unknown): number | null {
  let parsed: number

  if (typeof raw === 'number') {
    parsed = raw
  } else if (typeof raw === 'string') {
    const trimmed = raw.trim()

    if (!/^\d+$/.test(trimmed)) return null

    parsed = Number(trimmed)
  } else {
    return null
  }

  if (!Number.isInteger(parsed) || parsed < 1 || parsed > 999) return null

  return parsed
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
