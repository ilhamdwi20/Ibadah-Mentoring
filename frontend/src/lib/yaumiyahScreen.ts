/**
 * Komponen layar Yaumiyah (Fase 5) - urutan, label, dan batas nilai.
 *
 * Mengikuti komponen backend `YaumiyahRules::COMPONENTS`:
 * jamaah, qiyam, dhuha, rawatib, matsurat_am, matsurat_pm, fasting, tilawah.
 * `jamaah` selalu 5x jumlah hari (BR-04), komponen lain 0..7 per minggu
 * (target), tilawah dihitung halaman.
 */
export type YmComponent =
  | 'jamaah'
  | 'qiyam'
  | 'dhuha'
  | 'rawatib'
  | 'matsurat_am'
  | 'matsurat_pm'
  | 'fasting'
  | 'tilawah'

export interface YmComponentDef {
  key: YmComponent
  label: string
  short: string
  /** 'count' = jamaah 0..5 per hari; 'boolean' = 0/1; 'pages' = tilawah. */
  kind: 'count' | 'boolean' | 'pages'
  /** Target default harian bila target pengguna belum ada. */
  dailyDefault: number
  /** Komponen yang boleh dikecualikan saat halangan (BR-04). */
  halanganExcludable: boolean
}

export const YMY_COMPONENTS: YmComponentDef[] = [
  { key: 'jamaah', label: 'Shalat berjamaah', short: 'Jamaah', kind: 'count', dailyDefault: 5, halanganExcludable: true },
  { key: 'qiyam', label: 'Qiyamul lail', short: 'Qiyam', kind: 'boolean', dailyDefault: 1, halanganExcludable: true },
  { key: 'dhuha', label: 'Dhuha', short: 'Dhuha', kind: 'boolean', dailyDefault: 1, halanganExcludable: true },
  { key: 'rawatib', label: 'Rawatib', short: 'Rawatib', kind: 'boolean', dailyDefault: 1, halanganExcludable: true },
  { key: 'matsurat_am', label: "Al-Ma'tsurat pagi", short: "Ma'tsurat pagi", kind: 'boolean', dailyDefault: 1, halanganExcludable: true },
  { key: 'matsurat_pm', label: "Al-Ma'tsurat petang", short: "Ma'tsurat petang", kind: 'boolean', dailyDefault: 1, halanganExcludable: true },
  { key: 'fasting', label: 'Puasa sunnah', short: 'Puasa', kind: 'boolean', dailyDefault: 1, halanganExcludable: true },
  { key: 'tilawah', label: 'Tilawah (halaman)', short: 'Tilawah', kind: 'pages', dailyDefault: 0, halanganExcludable: true },
]

export const YMY_BY_KEY: Record<YmComponent, YmComponentDef> = YMY_COMPONENTS.reduce(
  (acc, item) => {
    acc[item.key] = item
    return acc
  },
  {} as Record<YmComponent, YmComponentDef>,
)

/** Nilai berikut saat tombol + ditekan. */
export function nextValue(def: YmComponentDef, current: number | null): number {
  const base = current ?? 0
  if (def.kind === 'count') return Math.min(5, base + 1)
  if (def.kind === 'boolean') return 1
  return base
}

/** Nilai berikut saat tombol − ditekan; null = belum diisi. */
export function previousValue(def: YmComponentDef, current: number | null): number | null {
  const base = current ?? 0
  if (def.kind === 'count') return base <= 1 ? null : base - 1
  if (def.kind === 'boolean') return null
  return base
}

/** Label tampilan untuk nilai komponen. */
export function displayValue(def: YmComponentDef, value: number | null, target: number): string {
  if (def.kind === 'boolean') {
    if (value === null) return 'Belum diisi'
    return value >= 1 ? 'Sudah' : 'Belum'
  }
  if (def.kind === 'pages') return `${value ?? 0} halaman`
  return `${value ?? 0} / ${target}`
}

/** Apakah komponen dianggap terpenuhi untuk ringkasan. */
export function isSatisfied(def: YmComponentDef, value: number | null, target: number): boolean {
  if (value === null) return false
  if (def.kind === 'boolean') return value >= 1
  return value >= Math.max(1, target)
}

/**
 * Persentase kepatuhan komponen: realisasi / target.
 * Mengembalikan null bila target 0 (tidak dinilai, BR-10).
 */
export function compliance(realization: number, target: number): number | null {
  if (!Number.isFinite(target) || target <= 0) return null
  return Math.round((realization / target) * 100)
}

/** Tanggal relatif dari hari ini: 'today' | 'yesterday' | null. */
export function relativeDay(date: string, today: string): 'today' | 'yesterday' | null {
  if (date === today) return 'today'
  if (date === addDaysString(today, -1)) return 'yesterday'
  return null
}

export function addDaysString(date: string, days: number): string {
  const [y, m, d] = date.split('-').map(Number)
  const dt = new Date(Date.UTC(y, (m ?? 1) - 1, d ?? 1))
  dt.setUTCDate(dt.getUTCDate() + days)
  const pad = (n: number): string => String(n).padStart(2, '0')
  return `${dt.getUTCFullYear()}-${pad(dt.getUTCMonth() + 1)}-${pad(dt.getUTCDate())}`
}
