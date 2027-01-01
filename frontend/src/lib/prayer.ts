/**
 * Logika jadwal sholat yang tidak bergantung pada zona waktu perangkat
 * (FR-PRY-02, FR-PRY-03, FR-PRY-04).
 *
 * Waktu sholat dari server adalah waktu lokal kota (WIB/WITA/WIT). Fungsi di
 * sini mengubahnya menjadi instan UTC memakai offset zona kota, sehingga
 * countdown dan suara adzan tetap benar walau zona waktu perangkat berbeda.
 */

import type { PrayerDay, PrayerTimeKey } from '@/types/ibadah'
import { addDays } from '@/lib/hijri'

export const PRAYER_ORDER: PrayerTimeKey[] = ['fajr', 'dhuhr', 'asr', 'maghrib', 'isha']

export const PRAYER_LABELS: Record<PrayerTimeKey, string> = {
  fajr: 'Subuh',
  dhuhr: 'Dzuhur',
  asr: 'Ashar',
  maghrib: 'Maghrib',
  isha: 'Isya',
}

const ZONE_OFFSETS: Record<string, number> = {
  'Asia/Jakarta': 7,
  'Asia/Makassar': 8,
  'Asia/Jayapura': 9,
}

export interface NextPrayer {
  key: PrayerTimeKey
  label: string
  date: string
  time: string
  instant: number
  remainingMs: number
  isTomorrow: boolean
}

/** Offset UTC (jam) untuk zona waktu kota; Indonesia tidak memakai DST. */
export function zoneOffsetHours(timeZone: string): number {
  return ZONE_OFFSETS[timeZone] ?? ZONE_OFFSETS['Asia/Jakarta']
}

function pad2(value: number): string {
  return String(value).padStart(2, '0')
}

/** Tanggal lokal kota (YYYY-MM-DD) pada instan tertentu. */
export function zonedDate(date: Date, timeZone: string): string {
  const shifted = new Date(date.getTime() + zoneOffsetHours(timeZone) * 3_600_000)

  return `${shifted.getUTCFullYear()}-${pad2(shifted.getUTCMonth() + 1)}-${pad2(shifted.getUTCDate())}`
}

/** Jam lokal kota (HH:mm) pada instan tertentu. */
export function zonedTime(date: Date, timeZone: string): string {
  const shifted = new Date(date.getTime() + zoneOffsetHours(timeZone) * 3_600_000)

  return `${pad2(shifted.getUTCHours())}:${pad2(shifted.getUTCMinutes())}`
}

/** Instan UTC (ms) untuk tanggal dan jam lokal kota; null bila format tidak valid. */
export function prayerInstant(dateStr: string, timeStr: string, timeZone: string): number | null {
  const dateMatch = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dateStr)
  const timeMatch = /^(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(timeStr)

  if (!dateMatch || !timeMatch) return null

  const year = Number(dateMatch[1])
  const month = Number(dateMatch[2])
  const day = Number(dateMatch[3])
  const hour = Number(timeMatch[1])
  const minute = Number(timeMatch[2])
  const second = timeMatch[3] ? Number(timeMatch[3]) : 0

  if (month < 1 || month > 12 || day < 1 || day > 31 || hour > 23 || minute > 59 || second > 59) {
    return null
  }

  return (
    Date.UTC(year, month - 1, day, hour, minute, second) -
    zoneOffsetHours(timeZone) * 3_600_000
  )
}

/** Kunci bulan YYYY-MM berikutnya. */
export function nextMonthKey(monthKey: string): string {
  const [year, month] = monthKey.split('-').map(Number)

  if (month === 12) return `${year + 1}-01`

  return `${year}-${pad2(month + 1)}`
}

/** Bulan berjalan dan bulan depan menurut tanggal lokal kota. */
export function targetMonths(now: Date, timeZone: string): [string, string] {
  const current = zonedDate(now, timeZone).slice(0, 7)

  return [current, nextMonthKey(current)]
}

/** Gabungkan daftar hari dari beberapa bulan, urut tanggal, tanpa duplikat. */
export function mergeDays(lists: PrayerDay[][]): PrayerDay[] {
  const byDate = new Map<string, PrayerDay>()

  for (const list of lists) {
    for (const day of list) {
      if (day && typeof day.date === 'string') {
        byDate.set(day.date, day)
      }
    }
  }

  return Array.from(byDate.values()).sort((a, b) => a.date.localeCompare(b.date))
}

function timesOfDay(day: PrayerDay): Array<{ key: PrayerTimeKey; time: string }> {
  const result: Array<{ key: PrayerTimeKey; time: string }> = []

  for (const key of PRAYER_ORDER) {
    const time = day[key]

    if (typeof time === 'string' && time.length > 0) {
      result.push({ key, time })
    }
  }

  return result
}

/** Waktu sholat pertama yang lebih besar dari sekarang; melewati batas bulan/tahun. */
export function findNextPrayer(now: Date, timeZone: string, days: PrayerDay[]): NextPrayer | null {
  const nowMs = now.getTime()
  const today = zonedDate(now, timeZone)
  const sorted = [...days].sort((a, b) => a.date.localeCompare(b.date))

  for (const day of sorted) {
    for (const { key, time } of timesOfDay(day)) {
      const instant = prayerInstant(day.date, time, timeZone)

      if (instant !== null && instant > nowMs) {
        return {
          key,
          label: PRAYER_LABELS[key],
          date: day.date,
          time,
          instant,
          remainingMs: instant - nowMs,
          isTomorrow: day.date > today,
        }
      }
    }
  }

  return null
}

/**
 * Waktu sholat yang baru saja tiba dalam jendela tertentu (untuk memicu adzan
 * satu kali tanpa menunggu batas detik). Bila ada beberapa, ambil yang terbaru.
 */
export function findDuePrayer(
  now: Date,
  timeZone: string,
  days: PrayerDay[],
  windowMs = 60_000,
): NextPrayer | null {
  const nowMs = now.getTime()
  const today = zonedDate(now, timeZone)
  let due: NextPrayer | null = null

  for (const day of days) {
    for (const { key, time } of timesOfDay(day)) {
      const instant = prayerInstant(day.date, time, timeZone)

      if (instant === null) continue

      const lateBy = nowMs - instant

      if (lateBy >= 0 && lateBy <= windowMs) {
        if (due === null || instant >= due.instant) {
          due = {
            key,
            label: PRAYER_LABELS[key],
            date: day.date,
            time,
            instant,
            remainingMs: instant - nowMs,
            isTomorrow: day.date > today,
          }
        }
      }
    }
  }

  return due
}

/** Format sisa waktu sebagai HH:MM:SS (tidak pernah negatif). */
export function formatCountdown(remainingMs: number): string {
  const totalSeconds = Math.max(0, Math.floor(remainingMs / 1000))
  const hours = Math.floor(totalSeconds / 3600)
  const minutes = Math.floor((totalSeconds % 3600) / 60)
  const seconds = totalSeconds % 60

  return `${pad2(hours)}:${pad2(minutes)}:${pad2(seconds)}`
}

/** Sisa waktu (ms) sampai instan tertentu; tidak pernah negatif. */
export function remainingUntil(instant: number, now: Date): number {
  return Math.max(0, instant - now.getTime())
}

/**
 * Banner pengingat puasa H-1 hanya tampil setelah Maghrib waktu kota
 * (atau 18:00 lokal bila jadwal hari ini tidak tersedia).
 */
export function shouldShowFastingReminder(
  now: Date,
  timeZone: string,
  days: PrayerDay[],
  reminder: { show: boolean },
): boolean {
  if (!reminder.show) return false

  const today = zonedDate(now, timeZone)
  const todaySchedule = days.find((day) => day.date === today)
  const maghribTime = todaySchedule?.maghrib ?? '18:00'
  const maghribInstant = prayerInstant(today, maghribTime, timeZone)

  return maghribInstant !== null && now.getTime() >= maghribInstant
}

/** Tanggal besok lokal kota. */
export function tomorrowInZone(now: Date, timeZone: string): string {
  return addDays(zonedDate(now, timeZone), 1)
}
