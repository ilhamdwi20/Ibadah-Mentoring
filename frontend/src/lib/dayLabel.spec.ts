import { describe, expect, it } from 'vitest'
import { datePart, formatClock, formatDateShort, formatDayLabel, formatRange } from './dayLabel'

describe('formatDateShort', () => {
  it('memformat YYYY-MM-DD menjadi "d Mon yyyy"', () => {
    expect(formatDateShort('2026-12-27')).toBe('27 Des 2026')
    expect(formatDateShort('2026-01-05')).toBe('5 Jan 2026')
    expect(formatDateShort('2026-08-17')).toBe('17 Agu 2026')
  })

  it('mengembalikan masukan apa adanya bila tidak valid', () => {
    expect(formatDateShort('bukan-tanggal')).toBe('bukan-tanggal')
  })
})

describe('formatDayLabel', () => {
  it('menyertakan nama hari Indonesia', () => {
    // 2026-12-27 adalah hari Ahad.
    expect(formatDayLabel('2026-12-27')).toBe('Ahad, 27 Des 2026')
  })
})

describe('formatRange', () => {
  it('meringkas rentang dalam bulan yang sama', () => {
    expect(formatRange('2026-12-21', '2026-12-27')).toBe('21–27 Des 2026')
  })

  it('menampilkan dua tanggal bila bulan berbeda', () => {
    expect(formatRange('2026-11-28', '2026-12-04')).toBe('28 Nov 2026 – 4 Des 2026')
  })

  it('menampilkan apa adanya bila masukan rusak', () => {
    expect(formatRange('x', 'y')).toBe('x – y')
  })
})

describe('formatClock', () => {
  it('mengubah HH:mm menjadi HH.mm', () => {
    expect(formatClock('04:30')).toBe('04.30')
    expect(formatClock('19:05:00')).toBe('19.05')
  })

  it('mengambil jam dari datetime server', () => {
    expect(formatClock('2026-12-27 18:45:12')).toBe('18.45')
  })

  it('kosong menjadi tanda strip', () => {
    expect(formatClock(null)).toBe('—')
    expect(formatClock(undefined)).toBe('—')
    expect(formatClock('')).toBe('—')
  })
})

describe('datePart', () => {
  it('mengambil bagian tanggal dari datetime', () => {
    expect(datePart('2026-12-27 18:45:12')).toBe('2026-12-27')
    expect(datePart('2026-12-27')).toBe('2026-12-27')
  })

  it('kosong menjadi string kosong', () => {
    expect(datePart(null)).toBe('')
    expect(datePart(undefined)).toBe('')
  })
})
