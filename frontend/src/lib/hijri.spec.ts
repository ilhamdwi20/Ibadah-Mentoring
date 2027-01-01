import { describe, it, expect } from 'vitest'
import { addDays, fastingOn, reasonLabel, toHijri, weekdayOf } from './hijri'

describe('kalender Hijriah tabular (FR-PRY-05)', () => {
  it('matches the Kuwaiti tabular conversion used by the server', () => {
    const result = toHijri('2000-01-01', 0)

    expect(result.year).toBe(1420)
    expect(result.month).toBe(9)
    expect(result.day).toBe(24)
    expect(result.month_name).toBe('Ramadhan')
    expect(result.formatted).toBe('24 Ramadhan 1420 H')
  })

  it('applies -1/0/+1 day offsets to the displayed Hijri date', () => {
    const base = toHijri('2026-12-31', 0)
    const plus = toHijri('2026-12-31', 1)
    const minus = toHijri('2026-12-31', -1)

    expect(plus.formatted).not.toBe(base.formatted)
    expect(minus.formatted).not.toBe(base.formatted)
    expect(plus.formatted).toBe(toHijri('2027-01-01', 0).formatted)
    expect(minus.formatted).toBe(toHijri('2026-12-30', 0).formatted)
  })

  it('shifts date strings without being affected by the device timezone', () => {
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(addDays('2027-01-01', -1)).toBe('2026-12-31')
    expect(addDays('2026-02-28', 1)).toBe('2026-03-01')
  })

  it('uses ISO weekday numbers with Monday = 1 and Sunday = 7', () => {
    expect(weekdayOf('2000-01-01')).toBe(6)
    expect(weekdayOf('2026-12-31')).toBe(4)
  })

  it('formats months in Indonesian names', () => {
    expect(toHijri('2000-01-01', 0).month_name).toBe('Ramadhan')
    expect(Object.values(toHijri('2000-01-01', 0)).join(' ')).toContain('Ramadhan')
  })
})

describe('aturan puasa sunnah BR-12 (FR-PRY-06, 07)', () => {
  it('excludes Ramadhan, Idul Fitri, and 10-13 Dzulhijjah entirely', () => {
    let checkedRamadhan = false
    let checkedIdulFitri = false
    let checkedHaram = false
    let checkedAyyamulDzulhijjah = false
    let checkedSeninKamis = false
    let checkedAyyamulBidh = false

    for (let date = '2026-01-01'; date <= '2027-12-31'; date = addDays(date, 1)) {
      const result = fastingOn(date, 0)
      const { month, day } = result.hijri

      if (month === 9 && !checkedRamadhan) {
        expect(result.is_excluded).toBe(true)
        expect(result.is_fasting_day).toBe(false)
        expect(result.exclusion_reasons).toContain('ramadhan')
        expect(result.reasons).toEqual([])
        checkedRamadhan = true
      }

      if (month === 10 && day === 1) {
        expect(result.is_excluded).toBe(true)
        expect(result.exclusion_reasons).toContain('idul_fitri')
        expect(result.is_fasting_day).toBe(false)
        checkedIdulFitri = true
      }

      if (month === 12 && day >= 10 && day <= 13) {
        expect(result.is_excluded).toBe(true)
        expect(result.exclusion_reasons).toContain('hari_haram_puasa')
        expect(result.is_fasting_day).toBe(false)
        checkedHaram = true
      }

      if (month === 12 && day === 14) {
        expect(result.is_excluded).toBe(false)
        expect(result.reasons).toContain('ayyamul_bidh')
        checkedAyyamulDzulhijjah = true
      }

      if (month === 3 && day === 13) {
        expect(result.is_excluded).toBe(false)
        expect(result.reasons).toContain('ayyamul_bidh')
        checkedAyyamulBidh = true
      }

      if (result.weekday === 1 && !result.is_excluded) {
        expect(result.reasons).toContain('senin_kamis')
        checkedSeninKamis = true
      }
    }

    expect(checkedRamadhan).toBe(true)
    expect(checkedIdulFitri).toBe(true)
    expect(checkedHaram).toBe(true)
    expect(checkedAyyamulDzulhijjah).toBe(true)
    expect(checkedAyyamulBidh).toBe(true)
    expect(checkedSeninKamis).toBe(true)
  })

  it('never marks an excluded day as a fasting day even on Monday or Thursday', () => {
    for (let date = '2026-01-01'; date <= '2027-12-31'; date = addDays(date, 1)) {
      const result = fastingOn(date, 1)

      if (result.is_excluded) {
        expect(result.is_fasting_day).toBe(false)
        expect(result.reasons).toEqual([])
      }
    }
  })

  it('labels reasons for the morning reminder message', () => {
    expect(reasonLabel('senin_kamis')).toBe('Senin-Kamis')
    expect(reasonLabel('ayyamul_bidh')).toBe('Ayyamul Bidh')
  })
})
