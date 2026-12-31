import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { City } from '@/types/ibadah'

/**
 * Preferensi perangkat (FR-QRN-08, FR-PRY-02, FR-PRY-04).
 *
 * Dark mode, ukuran font Arab, status suara adzan, kota pilihan guest, dan
 * hitungan tasbih disimpan di localStorage agar bertahan setelah aplikasi
 * ditutup. Preferensi kota pengguna login juga disinkronkan ke server lewat
 * prayer store (`PUT /me/prayer-preference`).
 */

export const PREFS_STORAGE_KEY = 'ihm.prefs'
export const TASBIH_STORAGE_KEY = 'ihm.tasbih'
export const ARABIC_FONT_MIN = 22
export const ARABIC_FONT_MAX = 44
export const ARABIC_FONT_DEFAULT = 30

interface StoredPrefs {
  darkMode: boolean
  arabicFontSize: number
  adzanEnabled: boolean
  prayerCity: City | null
  hijriOffset: number
}

interface StoredTasbih {
  counts: Record<string, number>
}

function clampFontSize(value: number): number {
  if (!Number.isFinite(value)) return ARABIC_FONT_DEFAULT

  return Math.max(ARABIC_FONT_MIN, Math.min(ARABIC_FONT_MAX, Math.round(value)))
}

function normalizeOffset(value: unknown): number {
  const parsed = Number(value)

  return parsed === -1 || parsed === 1 ? parsed : 0
}

function readJson<T>(key: string): T | null {
  if (typeof localStorage === 'undefined') return null

  try {
    const raw = localStorage.getItem(key)

    if (!raw) return null

    return JSON.parse(raw) as T
  } catch {
    return null
  }
}

function writeJson(key: string, value: unknown): void {
  if (typeof localStorage === 'undefined') return

  try {
    localStorage.setItem(key, JSON.stringify(value))
  } catch {
    // Penyimpanan dapat penuh atau diblokir; aplikasi tetap berjalan.
  }
}

function loadPrefs(): StoredPrefs {
  const raw = readJson<Partial<StoredPrefs>>(PREFS_STORAGE_KEY)

  return {
    darkMode: raw?.darkMode === true,
    arabicFontSize: clampFontSize(Number(raw?.arabicFontSize ?? ARABIC_FONT_DEFAULT)),
    adzanEnabled: raw?.adzanEnabled === true,
    prayerCity: raw?.prayerCity ?? null,
    hijriOffset: normalizeOffset(raw?.hijriOffset),
  }
}

function loadTasbih(): Record<string, number> {
  const raw = readJson<Partial<StoredTasbih>>(TASBIH_STORAGE_KEY)
  const counts = raw?.counts
  const clean: Record<string, number> = {}

  if (counts && typeof counts === 'object') {
    for (const [key, value] of Object.entries(counts)) {
      const parsed = Number(value)

      if (Number.isFinite(parsed) && parsed >= 0) {
        clean[key] = Math.trunc(parsed)
      }
    }
  }

  return clean
}

export const usePrefsStore = defineStore('prefs', () => {
  const initial = loadPrefs()

  const darkMode = ref(initial.darkMode)
  const arabicFontSize = ref(initial.arabicFontSize)
  const adzanEnabled = ref(initial.adzanEnabled)
  const prayerCity = ref<City | null>(initial.prayerCity)
  const hijriOffset = ref(initial.hijriOffset)
  const tasbihCounts = ref<Record<string, number>>(loadTasbih())

  const theme = computed(() => (darkMode.value ? 'dark' : 'light'))

  function persistPrefs(): void {
    writeJson(PREFS_STORAGE_KEY, {
      darkMode: darkMode.value,
      arabicFontSize: arabicFontSize.value,
      adzanEnabled: adzanEnabled.value,
      prayerCity: prayerCity.value,
      hijriOffset: hijriOffset.value,
    } satisfies StoredPrefs)
  }

  function persistTasbih(): void {
    writeJson(TASBIH_STORAGE_KEY, { counts: tasbihCounts.value } satisfies StoredTasbih)
  }

  /** Terapkan tema dan ukuran font Arab ke dokumen. */
  function applyDocument(): void {
    if (typeof document === 'undefined') return

    document.documentElement.dataset.theme = theme.value
    document.documentElement.style.setProperty('--arabic-font-size', `${arabicFontSize.value}px`)
  }

  function setDarkMode(value: boolean): void {
    darkMode.value = value
    persistPrefs()
    applyDocument()
  }

  function setArabicFontSize(value: number): void {
    arabicFontSize.value = clampFontSize(value)
    persistPrefs()
    applyDocument()
  }

  function setAdzanEnabled(value: boolean): void {
    adzanEnabled.value = value
    persistPrefs()
  }

  function setPrayerCity(city: City | null): void {
    prayerCity.value = city
    persistPrefs()
  }

  function setHijriOffset(value: number): void {
    hijriOffset.value = normalizeOffset(value)
    persistPrefs()
  }

  function tasbihCount(itemId: number): number {
    return tasbihCounts.value[String(itemId)] ?? 0
  }

  function incrementTasbih(itemId: number): number {
    const key = String(itemId)
    const next = (tasbihCounts.value[key] ?? 0) + 1
    tasbihCounts.value = { ...tasbihCounts.value, [key]: next }
    persistTasbih()

    return next
  }

  function resetTasbih(itemId: number): void {
    const key = String(itemId)
    const next = { ...tasbihCounts.value }
    delete next[key]
    tasbihCounts.value = next
    persistTasbih()
  }

  /** Bersihkan keadaan di memori setelah logout (penyimpanan sudah dihapus SEC-10). */
  function resetAfterLogout(): void {
    darkMode.value = false
    arabicFontSize.value = ARABIC_FONT_DEFAULT
    adzanEnabled.value = false
    prayerCity.value = null
    hijriOffset.value = 0
    tasbihCounts.value = {}
    applyDocument()
  }

  return {
    darkMode,
    arabicFontSize,
    adzanEnabled,
    prayerCity,
    hijriOffset,
    tasbihCounts,
    theme,
    applyDocument,
    setDarkMode,
    setArabicFontSize,
    setAdzanEnabled,
    setPrayerCity,
    setHijriOffset,
    tasbihCount,
    incrementTasbih,
    resetTasbih,
    resetAfterLogout,
  }
})
