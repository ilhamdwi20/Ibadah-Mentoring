/**
 * Kalender Hijriah tabular Kuwaiti (FR-PRY-05..07, BR-12).
 *
 * Fungsi murni ini adalah cermin sisi klien dari CalendarService agar tanggal
 * Hijriah dan pengingat puasa tetap dapat ditampilkan saat offline. Saat
 * online, offset resmi dari server (`GET /calendar/hijri`) disimpan di
 * preferensi dan dipakai di sini.
 */

export interface HijriParts {
  day: number
  month: number
  year: number
  month_name: string
  formatted: string
}

export interface FastingDay {
  date: string
  weekday: number
  weekday_name: string
  hijri: HijriParts
  is_excluded: boolean
  exclusion_reasons: string[]
  is_fasting_day: boolean
  reasons: string[]
}

export const HIJRI_MONTHS: Record<number, string> = {
  1: 'Muharram',
  2: 'Safar',
  3: 'Rabiul Awal',
  4: 'Rabiul Akhir',
  5: 'Jumadil Awal',
  6: 'Jumadil Akhir',
  7: 'Rajab',
  8: "Sya'ban",
  9: 'Ramadhan',
  10: 'Syawal',
  11: "Dzulqa'dah",
  12: 'Dzulhijjah',
}

const WEEKDAYS: Record<number, string> = {
  1: 'Senin',
  2: 'Selasa',
  3: 'Rabu',
  4: 'Kamis',
  5: 'Jumat',
  6: 'Sabtu',
  7: 'Minggu',
}

function pad2(value: number): string {
  return String(value).padStart(2, '0')
}

/** Tambah/kurang hari pada tanggal YYYY-MM-DD tanpa terpengaruh zona waktu perangkat. */
export function addDays(dateStr: string, days: number): string {
  const [year, month, day] = dateStr.split('-').map(Number)
  const date = new Date(Date.UTC(year, month - 1, day + days))

  return `${date.getUTCFullYear()}-${pad2(date.getUTCMonth() + 1)}-${pad2(date.getUTCDate())}`
}

/** Nomor hari ISO: Senin = 1 ... Minggu = 7. */
export function weekdayOf(dateStr: string): number {
  const [year, month, day] = dateStr.split('-').map(Number)
  const weekday = new Date(Date.UTC(year, month - 1, day)).getUTCDay()

  return weekday === 0 ? 7 : weekday
}

function gregorianToJdn(year: number, month: number, day: number): number {
  const a = Math.trunc((14 - month) / 12)
  const y = year + 4800 - a
  const m = month + 12 * a - 3

  return (
    day +
    Math.trunc((153 * m + 2) / 5) +
    365 * y +
    Math.trunc(y / 4) -
    Math.trunc(y / 100) +
    Math.trunc(y / 400) -
    32045
  )
}

export function toHijri(gregorianDate: string, offset = 0): HijriParts {
  const shifted = addDays(gregorianDate, offset)
  const [year, month, day] = shifted.split('-').map(Number)
  const jd = gregorianToJdn(year, month, day)

  let l = jd - 1948440 + 10632
  const n = Math.trunc((l - 1) / 10631)
  l = l - 10631 * n + 354

  const j =
    Math.trunc((10985 - l) / 5316) * Math.trunc((50 * l) / 17719) +
    Math.trunc(l / 5670) * Math.trunc((43 * l) / 15238)

  l =
    l -
    Math.trunc((30 - j) / 15) * Math.trunc((17719 * j) / 50) -
    Math.trunc(j / 16) * Math.trunc((15238 * j) / 43) +
    29

  let hijriMonth = Math.trunc((24 * l) / 709)
  const hijriDay = l - Math.trunc((709 * hijriMonth) / 24)
  const hijriYear = 30 * n + j - 30

  hijriMonth = Math.max(1, Math.min(12, hijriMonth))
  const monthName = HIJRI_MONTHS[hijriMonth] ?? ''

  return {
    day: hijriDay,
    month: hijriMonth,
    year: hijriYear,
    month_name: monthName,
    formatted: `${hijriDay} ${monthName} ${hijriYear} H`,
  }
}

/** Aturan puasa sunnah BR-12 (sama dengan CalendarService::fastingOn). */
export function fastingOn(date: string, offset = 0): FastingDay {
  const hijri = toHijri(date, offset)
  const weekday = weekdayOf(date)
  const reasons: string[] = []
  const excluded: string[] = []

  const { month, day } = hijri

  if (month === 9) excluded.push('ramadhan')
  if (month === 10 && day === 1) excluded.push('idul_fitri')
  if (month === 12 && day >= 10 && day <= 13) excluded.push('hari_haram_puasa')

  if (excluded.length === 0) {
    if (weekday === 1 || weekday === 4) {
      reasons.push('senin_kamis')
    }

    const isAyyamulBidh = month === 12 ? day === 14 || day === 15 : day >= 13 && day <= 15

    if (isAyyamulBidh) {
      reasons.push('ayyamul_bidh')
    }
  }

  return {
    date,
    weekday,
    weekday_name: WEEKDAYS[weekday] ?? '',
    hijri,
    is_excluded: excluded.length > 0,
    exclusion_reasons: excluded,
    is_fasting_day: excluded.length === 0 && reasons.length > 0,
    reasons,
  }
}

export function reasonLabel(reason: string): string {
  if (reason === 'senin_kamis') return 'Senin-Kamis'
  if (reason === 'ayyamul_bidh') return 'Ayyamul Bidh'

  return reason
}
