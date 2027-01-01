/**
 * Tipe data Fase 4: jadwal sholat, kalender, Al-Qur'an, dzikir, bookmark.
 * Bentuknya mengikuti docs/api-openapi.yaml.
 */

export type PrayerTimeKey = 'fajr' | 'dhuhr' | 'asr' | 'maghrib' | 'isha'

export interface City {
  id: number
  code: string
  province: string
  name: string
  timezone: string
  zone: 'WIB' | 'WITA' | 'WIT'
}

export interface CitiesMeta {
  total: number
  provinces: string[]
  source: string
}

export interface PrayerDay {
  date: string
  imsak: string | null
  fajr: string | null
  sunrise: string | null
  dhuhr: string | null
  asr: string | null
  maghrib: string | null
  isha: string | null
  source?: string
}

export interface PrayerSchedulePayload {
  city: City
  month: string
  days: PrayerDay[]
}

export interface PrayerScheduleMeta {
  provider: string
  source: 'provider' | 'cache'
  cached: boolean
  stale: boolean
  fetched_at: string
  notice: string | null
}

export interface HijriDate {
  day: number
  month: number
  year: number
  month_name: string
  formatted: string
}

export interface HijriPayload {
  gregorian: string
  hijri: HijriDate
  offset: number
  source: string
  offset_source: string
}

export interface FastingDay {
  date: string
  weekday: number
  weekday_name: string
  hijri: HijriDate
  is_excluded: boolean
  exclusion_reasons: string[]
  is_fasting_day: boolean
  reasons: string[]
}

export interface FastingReminder {
  show: boolean
  target_date: string
  hijri: HijriDate
  reasons: string[]
  message: string | null
}

export interface FastingPayload {
  date: string
  offset: number
  source: string
  today: FastingDay
  tomorrow: FastingDay
  reminder_tonight: FastingReminder
}

export interface QuranSurahSummary {
  nomor: number
  name: string
  arabic_name: string | null
  translation: string | null
  ayah_count: number
  revelation: string | null
}

export interface QuranAyah {
  surah: number
  ayah: number
  arabic: string
  translation: string
  latin: string | null
  tafsir: string | null
  juz: number | null
  page: number | null
  tajwid: string | null
  audio_url: string | null
  surah_name?: string | null
}

export interface QuranSurahDetail extends QuranSurahSummary {
  ayahs: QuranAyah[]
}

export interface QuranJuzPayload {
  juz: number
  ayahs: QuranAyah[]
}

export type DhikrType = 'doa' | 'matsurat' | 'tasbih'

export interface DhikrItem {
  id: number
  type: DhikrType
  variant: string | null
  session: string | null
  order: number
  title: string | null
  arabic: string | null
  translation: string | null
  source: string | null
  verified_by: string | null
}

export interface ContentVersionMeta {
  version?: string
  checksum?: string
  published_at?: string
  license_ref?: string | null
  verified_by?: string | null
}

export interface BookmarkAyahText {
  arabic: string
  translation: string
}

export interface BookmarkItem {
  id: number
  type: 'bookmark' | 'last_read'
  surah: number | null
  ayah: number | null
  surah_name: string | null
  note: string | null
  ayah_text: BookmarkAyahText | null
  created_at: string
  updated_at: string
}

export interface BookmarksPayload {
  bookmarks: BookmarkItem[]
  last_read: BookmarkItem | null
}

export interface MetaVersionPayload {
  api_version: string
  datasets: Record<string, { version: string; checksum: string; published_at: string }>
}

export interface QuranJuzInfo {
  juz: number
  start: { surah: number; ayah: number } | null
  ayah_count: number
}

/** Dataset Al-Qur'an utuh untuk IndexedDB (FR-QRN-05). */
export interface QuranDataset {
  surahs: QuranSurahDetail[]
  juz: QuranJuzInfo[]
  ayah_count: number
  source: string
  juz_source: string
}

/** Dataset dzikir utuh untuk IndexedDB (FR-QRN-03, 04, 05). */
export interface DhikrDataset {
  doa: DhikrItem[]
  matsurat: DhikrItem[]
  tasbih: DhikrItem[]
}

export interface CitiesDataset {
  cities: City[]
  provinces: string[]
}

export interface DatasetVersionInfo {
  version: string
  checksum: string
  published_at?: string
}
