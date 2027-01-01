import { describe, expect, it } from 'vitest'
import {
  YMY_BY_KEY,
  YMY_COMPONENTS,
  addDaysString,
  compliance,
  displayValue,
  isSatisfied,
  nextValue,
  previousValue,
  relativeDay,
} from './yaumiyahScreen'

describe('yaumiyahScreen - komponen', () => {
  it('memuat 8 komponen dalam urutan backend', () => {
    expect(YMY_COMPONENTS.map((c) => c.key)).toEqual([
      'jamaah',
      'qiyam',
      'dhuha',
      'rawatib',
      'matsurat_am',
      'matsurat_pm',
      'fasting',
      'tilawah',
    ])
    expect(Object.keys(YMY_BY_KEY)).toHaveLength(8)
  })

  it('jamaah bertipe count dengan batas harian 5', () => {
    expect(YMY_BY_KEY.jamaah.kind).toBe('count')
    expect(YMY_BY_KEY.jamaah.dailyDefault).toBe(5)
  })

  it('tilawah bertipe pages, lainnya boolean', () => {
    expect(YMY_BY_KEY.tilawah.kind).toBe('pages')
    expect(YMY_BY_KEY.qiyam.kind).toBe('boolean')
    expect(YMY_BY_KEY.rawatib.kind).toBe('boolean')
  })
})

describe('nextValue / previousValue', () => {
  it('count naik hingga maksimum 5', () => {
    const def = YMY_BY_KEY.jamaah
    expect(nextValue(def, null)).toBe(1)
    expect(nextValue(def, 4)).toBe(5)
    expect(nextValue(def, 5)).toBe(5)
  })

  it('count turun; 1 -> null (belum diisi)', () => {
    const def = YMY_BY_KEY.jamaah
    expect(previousValue(def, 5)).toBe(4)
    expect(previousValue(def, 1)).toBeNull()
    expect(previousValue(def, null)).toBeNull()
  })

  it('boolean + menjadi 1, − menjadi null', () => {
    const def = YMY_BY_KEY.qiyam
    expect(nextValue(def, null)).toBe(1)
    expect(nextValue(def, 0)).toBe(1)
    expect(previousValue(def, 1)).toBeNull()
  })

  it('pages tidak berubah lewat stepper', () => {
    const def = YMY_BY_KEY.tilawah
    expect(nextValue(def, 3)).toBe(3)
    expect(previousValue(def, 3)).toBe(3)
  })
})

describe('displayValue', () => {
  it('boolean: Belum diisi / Sudah / Belum', () => {
    const def = YMY_BY_KEY.dhuha
    expect(displayValue(def, null, 1)).toBe('Belum diisi')
    expect(displayValue(def, 1, 1)).toBe('Sudah')
    expect(displayValue(def, 0, 1)).toBe('Belum')
  })

  it('pages menampilkan jumlah halaman', () => {
    expect(displayValue(YMY_BY_KEY.tilawah, 4, 0)).toBe('4 halaman')
    expect(displayValue(YMY_BY_KEY.tilawah, null, 0)).toBe('0 halaman')
  })

  it('count menampilkan nilai / target', () => {
    expect(displayValue(YMY_BY_KEY.jamaah, 3, 5)).toBe('3 / 5')
  })
})

describe('isSatisfied', () => {
  it('null tidak pernah terpenuhi', () => {
    expect(isSatisfied(YMY_BY_KEY.qiyam, null, 1)).toBe(false)
  })

  it('boolean terpenuhi bila >= 1', () => {
    expect(isSatisfied(YMY_BY_KEY.qiyam, 1, 1)).toBe(true)
    expect(isSatisfied(YMY_BY_KEY.qiyam, 0, 1)).toBe(false)
  })

  it('count terpenuhi bila >= target', () => {
    expect(isSatisfied(YMY_BY_KEY.jamaah, 5, 5)).toBe(true)
    expect(isSatisfied(YMY_BY_KEY.jamaah, 4, 5)).toBe(false)
  })
})

describe('compliance', () => {
  it('menghitung persentase realisasi/target', () => {
    expect(compliance(3, 4)).toBe(75)
    expect(compliance(4, 4)).toBe(100)
  })

  it('target 0 atau tidak valid = null (BR-10)', () => {
    expect(compliance(3, 0)).toBeNull()
    expect(compliance(3, -1)).toBeNull()
    expect(compliance(3, Number.NaN)).toBeNull()
  })
})

describe('tanggal relatif', () => {
  it('relativeDay mengenali hari ini dan kemarin', () => {
    expect(relativeDay('2026-12-31', '2026-12-31')).toBe('today')
    expect(relativeDay('2026-12-30', '2026-12-31')).toBe('yesterday')
    expect(relativeDay('2026-12-29', '2026-12-31')).toBeNull()
  })

  it('addDaysString melintasi batas bulan dan tahun', () => {
    expect(addDaysString('2026-01-01', -1)).toBe('2025-12-31')
    expect(addDaysString('2026-02-28', 1)).toBe('2026-03-01')
    expect(addDaysString('2026-12-31', 1)).toBe('2027-01-01')
  })
})
