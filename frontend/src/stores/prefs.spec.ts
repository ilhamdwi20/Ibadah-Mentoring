import { beforeEach, describe, expect, it } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import {
  ARABIC_FONT_DEFAULT,
  ARABIC_FONT_MAX,
  ARABIC_FONT_MIN,
  PREFS_STORAGE_KEY,
  TASBIH_STORAGE_KEY,
  usePrefsStore,
} from './prefs'
import type { City } from '@/types/ibadah'

const makassar: City = {
  id: 2,
  code: 'c-makassar',
  province: 'Sulawesi Selatan',
  name: 'Kota Makassar',
  timezone: 'Asia/Makassar',
  zone: 'WITA',
}

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  delete document.documentElement.dataset.theme
  document.documentElement.style.removeProperty('--arabic-font-size')
})

describe('preferensi perangkat (FR-QRN-08, FR-PRY-02, FR-PRY-04)', () => {
  it('defaults to light mode and a readable Arabic font size', () => {
    const prefs = usePrefsStore()

    expect(prefs.darkMode).toBe(false)
    expect(prefs.arabicFontSize).toBe(ARABIC_FONT_DEFAULT)
    expect(prefs.adzanEnabled).toBe(false)
    expect(prefs.prayerCity).toBeNull()
  })

  it('persists dark mode and applies it to the document root', () => {
    const prefs = usePrefsStore()
    prefs.setDarkMode(true)

    expect(document.documentElement.dataset.theme).toBe('dark')
    expect(JSON.parse(localStorage.getItem(PREFS_STORAGE_KEY) ?? '{}').darkMode).toBe(true)

    setActivePinia(createPinia())
    const reloaded = usePrefsStore()
    expect(reloaded.darkMode).toBe(true)

    reloaded.setDarkMode(false)
    expect(document.documentElement.dataset.theme).toBe('light')
  })

  it('clamps and persists the Arabic font size', () => {
    const prefs = usePrefsStore()

    prefs.setArabicFontSize(10)
    expect(prefs.arabicFontSize).toBe(ARABIC_FONT_MIN)
    expect(document.documentElement.style.getPropertyValue('--arabic-font-size')).toBe(
      `${ARABIC_FONT_MIN}px`,
    )

    prefs.setArabicFontSize(999)
    expect(prefs.arabicFontSize).toBe(ARABIC_FONT_MAX)

    prefs.setArabicFontSize(34)
    expect(JSON.parse(localStorage.getItem(PREFS_STORAGE_KEY) ?? '{}').arabicFontSize).toBe(34)
  })

  it('persists guest city choice and adzan setting', () => {
    const prefs = usePrefsStore()
    prefs.setPrayerCity(makassar)
    prefs.setAdzanEnabled(true)

    const stored = JSON.parse(localStorage.getItem(PREFS_STORAGE_KEY) ?? '{}')
    expect(stored.prayerCity.code).toBe('c-makassar')
    expect(stored.adzanEnabled).toBe(true)

    setActivePinia(createPinia())
    const reloaded = usePrefsStore()
    expect(reloaded.prayerCity?.timezone).toBe('Asia/Makassar')
    expect(reloaded.adzanEnabled).toBe(true)
  })

  it('keeps tasbih counts across navigation (new store instance) and supports reset', () => {
    const prefs = usePrefsStore()
    prefs.incrementTasbih(7)
    prefs.incrementTasbih(7)
    prefs.incrementTasbih(8)

    expect(prefs.tasbihCount(7)).toBe(2)
    expect(prefs.tasbihCount(8)).toBe(1)

    const stored = JSON.parse(localStorage.getItem(TASBIH_STORAGE_KEY) ?? '{}')
    expect(stored.counts).toEqual({ '7': 2, '8': 1 })

    // Pindah layar lalu kembali = store baru yang membaca localStorage.
    setActivePinia(createPinia())
    const reloaded = usePrefsStore()
    expect(reloaded.tasbihCount(7)).toBe(2)
    expect(reloaded.tasbihCount(8)).toBe(1)

    reloaded.resetTasbih(7)
    expect(reloaded.tasbihCount(7)).toBe(0)
    expect(reloaded.tasbihCount(8)).toBe(1)
    expect(JSON.parse(localStorage.getItem(TASBIH_STORAGE_KEY) ?? '{}').counts).toEqual({
      '8': 1,
    })
  })

  it('normalizes the server hijri offset to -1, 0, or +1', () => {
    const prefs = usePrefsStore()

    prefs.setHijriOffset(1)
    expect(prefs.hijriOffset).toBe(1)
    prefs.setHijriOffset(-1)
    expect(prefs.hijriOffset).toBe(-1)
    prefs.setHijriOffset(4)
    expect(prefs.hijriOffset).toBe(0)
  })

  it('clears in-memory state after logout', () => {
    const prefs = usePrefsStore()
    prefs.setDarkMode(true)
    prefs.setArabicFontSize(40)
    prefs.setPrayerCity(makassar)
    prefs.incrementTasbih(1)

    prefs.resetAfterLogout()

    expect(prefs.darkMode).toBe(false)
    expect(prefs.arabicFontSize).toBe(ARABIC_FONT_DEFAULT)
    expect(prefs.prayerCity).toBeNull()
    expect(prefs.tasbihCount(1)).toBe(0)
    expect(document.documentElement.dataset.theme).toBe('light')
  })
})
