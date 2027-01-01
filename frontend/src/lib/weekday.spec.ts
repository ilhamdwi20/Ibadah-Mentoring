import { describe, expect, it } from 'vitest'
import { WEEKDAYS, WEEKDAYS_SHORT, weekdayLabel, weekdayShortLabel } from './weekday'

describe('weekday', () => {
  it('memuat 7 hari ISO Senin..Minggu', () => {
    expect(WEEKDAYS).toEqual(['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'])
    expect(WEEKDAYS_SHORT).toHaveLength(7)
  })

  it('weekdayLabel memetakan 1..7', () => {
    expect(weekdayLabel(1)).toBe('Senin')
    expect(weekdayLabel(6)).toBe('Sabtu')
    expect(weekdayLabel(7)).toBe('Minggu')
  })

  it('weekdayShortLabel mengembalikan label singkat', () => {
    expect(weekdayShortLabel(1)).toBe('Sen')
    expect(weekdayShortLabel(7)).toBe('Ahd')
  })

  it('nilai di luar 1..7 menjadi tanda strip', () => {
    expect(weekdayLabel(0)).toBe('-')
    expect(weekdayLabel(8)).toBe('-')
    expect(weekdayShortLabel(0)).toBe('-')
  })
})
