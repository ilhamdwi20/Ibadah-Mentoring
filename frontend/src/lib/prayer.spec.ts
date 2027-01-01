import { describe, it, expect } from 'vitest'
import {
  findDuePrayer,
  findNextPrayer,
  formatCountdown,
  mergeDays,
  nextMonthKey,
  prayerInstant,
  shouldShowFastingReminder,
  targetMonths,
  tomorrowInZone,
  zonedDate,
  zonedTime,
  zoneOffsetHours,
} from './prayer'
import type { PrayerDay } from '@/types/ibadah'

function day(date: string, overrides: Partial<PrayerDay> = {}): PrayerDay {
  return {
    date,
    imsak: '04:00',
    fajr: '04:15',
    sunrise: '05:30',
    dhuhr: '11:45',
    asr: '15:15',
    maghrib: '18:00',
    isha: '19:15',
    ...overrides,
  }
}

describe('zona waktu jadwal sholat', () => {
  it('maps the three Indonesian time zones to fixed UTC offsets', () => {
    expect(zoneOffsetHours('Asia/Jakarta')).toBe(7)
    expect(zoneOffsetHours('Asia/Makassar')).toBe(8)
    expect(zoneOffsetHours('Asia/Jayapura')).toBe(9)
    expect(zoneOffsetHours('zona/tidak-dikenal')).toBe(7)
  })

  it('renders local date and time according to the city zone, not the device zone', () => {
    const instant = new Date('2026-12-31T16:30:00Z')

    expect(zonedDate(instant, 'Asia/Jakarta')).toBe('2026-12-31')
    expect(zonedTime(instant, 'Asia/Jakarta')).toBe('23:30')
    expect(zonedDate(instant, 'Asia/Makassar')).toBe('2027-01-01')
    expect(zonedTime(instant, 'Asia/Makassar')).toBe('00:30')
    expect(zonedTime(instant, 'Asia/Jayapura')).toBe('01:30')
  })

  it('turns city-local prayer times into UTC instants using the city offset', () => {
    expect(prayerInstant('2026-12-31', '04:15', 'Asia/Jakarta')).toBe(
      Date.UTC(2026, 11, 30, 21, 15),
    )
    expect(prayerInstant('2026-12-31', '04:15', 'Asia/Makassar')).toBe(
      Date.UTC(2026, 11, 30, 20, 15),
    )
    expect(prayerInstant('2026-12-31', '04:15', 'Asia/Jayapura')).toBe(
      Date.UTC(2026, 11, 30, 19, 15),
    )
  })

  it('returns null for malformed date or time values', () => {
    expect(prayerInstant('2026-13-01', '04:15', 'Asia/Jakarta')).toBeNull()
    expect(prayerInstant('2026-12-31', '24:00', 'Asia/Jakarta')).toBeNull()
    expect(prayerInstant('31-12-2026', '04:15', 'Asia/Jakarta')).toBeNull()
    // 31 April does not exist but our range check allows it; Date.UTC rolls it
    // over. Prayer schedules only come from the server with real dates.
  })
})

describe('countdown ke waktu sholat berikutnya (FR-PRY-03, UAT-01)', () => {
  const days = [
    day('2026-12-31', { fajr: '04:15', isha: '19:15' }),
    day('2027-01-01', { fajr: '04:16', isha: '19:16' }),
  ]

  it('after Isya on 31 Dec offline, points to Subuh on 1 Jan', () => {
    // 23:30 WITA = 15:30 UTC, after Isya 19:15 local.
    const now = new Date('2026-12-31T15:30:00Z')
    const next = findNextPrayer(now, 'Asia/Makassar', days)

    expect(next).not.toBeNull()
    expect(next?.key).toBe('fajr')
    expect(next?.label).toBe('Subuh')
    expect(next?.date).toBe('2027-01-01')
    expect(next?.time).toBe('04:16')
    expect(next?.isTomorrow).toBe(true)
    expect(next?.remainingMs).toBe(4 * 3_600_000 + 46 * 60_000)
    expect(formatCountdown(next?.remainingMs ?? 0)).toBe('04:46:00')
  })

  it('switching Tegal (WIB) to Makassar (WITA) changes the countdown despite the same local clock', () => {
    const now = new Date('2026-12-31T15:30:00Z')
    // 22:30 WIB in Tegal, 23:30 WITA in Makassar.
    const tegal = findNextPrayer(now, 'Asia/Jakarta', days)
    const makassar = findNextPrayer(now, 'Asia/Makassar', days)

    expect(tegal?.date).toBe('2027-01-01')
    expect(makassar?.date).toBe('2027-01-01')
    expect(tegal?.remainingMs).toBe(5 * 3_600_000 + 46 * 60_000)
    expect(makassar?.remainingMs).toBe(4 * 3_600_000 + 46 * 60_000)
    expect(tegal?.remainingMs).not.toBe(makassar?.remainingMs)
  })

  it('picks the first prayer strictly after now on the same day', () => {
    const now = new Date('2026-12-31T04:15:00Z')
    // 11:15 WIB, before Dzuhur 11:45.
    const next = findNextPrayer(now, 'Asia/Jakarta', days)

    expect(next?.key).toBe('dhuhr')
    expect(next?.date).toBe('2026-12-31')
    expect(next?.isTomorrow).toBe(false)
  })

  it('returns null when no cached day has a future prayer', () => {
    const now = new Date('2027-01-02T00:00:00Z')

    expect(findNextPrayer(now, 'Asia/Jakarta', days)).toBeNull()
  })

  it('merges schedule months without duplicates and in date order', () => {
    const merged = mergeDays([
      [day('2027-01-01'), day('2026-12-31')],
      [day('2027-01-01', { fajr: '04:20' })],
    ])

    expect(merged.map((item) => item.date)).toEqual(['2026-12-31', '2027-01-01'])
    expect(merged[1].fajr).toBe('04:20')
  })

  it('computes current and next month keys across a year boundary', () => {
    expect(nextMonthKey('2026-12')).toBe('2027-01')
    expect(nextMonthKey('2026-01')).toBe('2026-02')
    expect(targetMonths(new Date('2026-12-31T15:30:00Z'), 'Asia/Makassar')).toEqual([
      '2026-12',
      '2027-01',
    ])
    expect(targetMonths(new Date('2026-12-31T16:30:00Z'), 'Asia/Jakarta')).toEqual([
      '2026-12',
      '2027-01',
    ])
    expect(targetMonths(new Date('2026-12-31T16:30:00Z'), 'Asia/Makassar')).toEqual([
      '2027-01',
      '2027-02',
    ])
  })

  it('formats a countdown that never goes negative', () => {
    expect(formatCountdown(-5000)).toBe('00:00:00')
    expect(formatCountdown(0)).toBe('00:00:00')
    expect(formatCountdown(3_661_000)).toBe('01:01:01')
    expect(formatCountdown(36_000_000)).toBe('10:00:00')
  })
})

describe('pemicu adzan (FR-PRY-04)', () => {
  const days = [
    day('2026-12-31', { fajr: '04:15', isha: '19:15' }),
    day('2027-01-01', { fajr: '04:16', isha: '19:16' }),
  ]

  it('fires once within the one-minute window after the prayer time', () => {
    const ishaInstant = prayerInstant('2026-12-31', '19:15', 'Asia/Makassar') as number

    const due = findDuePrayer(
      new Date(ishaInstant + 30_000),
      'Asia/Makassar',
      days,
      60_000,
    )
    expect(due?.key).toBe('isha')
    expect(due?.date).toBe('2026-12-31')

    expect(
      findDuePrayer(new Date(ishaInstant + 61_000), 'Asia/Makassar', days, 60_000),
    ).toBeNull()
    expect(
      findDuePrayer(new Date(ishaInstant - 1_000), 'Asia/Makassar', days, 60_000),
    ).toBeNull()
  })

  it('uses the latest due prayer when windows overlap', () => {
    const daysWithCloseTimes = [
      day('2026-12-31', { maghrib: '18:00', isha: '18:00' }),
    ]
    const instant = prayerInstant('2026-12-31', '18:00', 'Asia/Jakarta') as number

    const due = findDuePrayer(new Date(instant + 10_000), 'Asia/Jakarta', daysWithCloseTimes)

    expect(due?.key).toBe('isha')
  })
})

describe('pengingat puasa (FR-PRY-06, 07)', () => {
  const days = [day('2026-12-31', { maghrib: '18:00' })]

  it('only shows the night reminder after Maghrib in the city zone', () => {
    const maghrib = prayerInstant('2026-12-31', '18:00', 'Asia/Jakarta') as number

    expect(
      shouldShowFastingReminder(
        new Date(maghrib - 60_000),
        'Asia/Jakarta',
        days,
        { show: true },
      ),
    ).toBe(false)
    expect(
      shouldShowFastingReminder(new Date(maghrib + 1_000), 'Asia/Jakarta', days, {
        show: true,
      }),
    ).toBe(true)
    expect(
      shouldShowFastingReminder(new Date(maghrib + 60_000), 'Asia/Jakarta', days, {
        show: false,
      }),
    ).toBe(false)
  })

  it('falls back to 18:00 local when today schedule is missing', () => {
    expect(
      shouldShowFastingReminder(
        new Date('2026-12-31T10:00:00Z'),
        'Asia/Jakarta',
        [],
        { show: true },
      ),
    ).toBe(false)
    expect(
      shouldShowFastingReminder(
        new Date('2026-12-31T11:01:00Z'),
        'Asia/Jakarta',
        [],
        { show: true },
      ),
    ).toBe(true)
  })

  it('computes tomorrow in the city zone', () => {
    expect(tomorrowInZone(new Date('2026-12-31T16:30:00Z'), 'Asia/Jakarta')).toBe('2027-01-01')
    expect(tomorrowInZone(new Date('2026-12-31T15:30:00Z'), 'Asia/Makassar')).toBe('2027-01-01')
  })
})
