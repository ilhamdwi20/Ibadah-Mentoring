import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { api, ApiError } from '@/api/client'
import { playAdzanAudio, primeAdzanAudio, stopAdzanAudio } from '@/lib/adzan'
import { addDays, fastingOn, reasonLabel, toHijri, type HijriParts } from '@/lib/hijri'
import { getDataset, getPrayerScheduleCache, putDataset, putPrayerScheduleCache } from '@/lib/idb'
import {
  findDuePrayer,
  findNextPrayer,
  formatCountdown,
  mergeDays,
  shouldShowFastingReminder,
  targetMonths,
  zonedDate,
  type NextPrayer,
} from '@/lib/prayer'
import { useAuthStore } from '@/stores/auth'
import { usePrefsStore } from '@/stores/prefs'
import type {
  CitiesDataset,
  City,
  FastingPayload,
  HijriPayload,
  PrayerScheduleMeta,
  PrayerSchedulePayload,
} from '@/types/ibadah'

/**
 * Jadwal sholat, countdown, adzan, Hijriah, dan pengingat puasa (FR-PRY-01..07).
 *
 * Cache jadwal disimpan di IndexedDB per kota+bulan (bulan berjalan dan bulan
 * depan). Bila penyedia gagal, jadwal tersimpan ditampilkan dengan pemberitahuan
 * "Menampilkan jadwal tersimpan." Countdown dan adzan memakai zona waktu kota,
 * bukan zona waktu perangkat.
 */

const ADZAN_WINDOW_MS = 60_000
const DEFAULT_TIMEZONE = 'Asia/Jakarta'

function buildLocalFasting(date: string, offset: number): FastingPayload {
  const today = fastingOn(date, offset)
  const tomorrow = fastingOn(addDays(date, 1), offset)
  const show = tomorrow.is_fasting_day

  return {
    date,
    offset,
    source: 'tabular-kuwaiti',
    today,
    tomorrow,
    reminder_tonight: {
      show,
      target_date: tomorrow.date,
      hijri: tomorrow.hijri,
      reasons: tomorrow.reasons,
      message: show
        ? `Besok ${tomorrow.date} puasa sunnah (${tomorrow.reasons.map(reasonLabel).join(', ')}).`
        : null,
    },
  }
}

function normalizeMeta(raw: unknown): PrayerScheduleMeta {
  const meta = (raw && typeof raw === 'object' ? raw : {}) as Partial<PrayerScheduleMeta>

  return {
    provider: typeof meta.provider === 'string' ? meta.provider : 'equran.id',
    source: meta.source === 'cache' ? 'cache' : 'provider',
    cached: meta.cached === true,
    stale: meta.stale === true,
    fetched_at: typeof meta.fetched_at === 'string' ? meta.fetched_at : new Date().toISOString(),
    notice: typeof meta.notice === 'string' ? meta.notice : null,
  }
}

export const usePrayerStore = defineStore('prayer', () => {
  const prefs = usePrefsStore()
  const auth = useAuthStore()

  const cities = ref<City[]>([])
  const provinces = ref<string[]>([])
  const citiesLoading = ref(false)
  const citiesLoaded = ref(false)
  const citiesError = ref<string | null>(null)

  const schedules = ref<Record<string, PrayerSchedulePayload>>({})
  const scheduleMetas = ref<Record<string, PrayerScheduleMeta>>({})
  const scheduleLoading = ref(false)
  const scheduleError = ref<string | null>(null)
  const scheduleCityCode = ref<string | null>(null)

  const preferenceSyncing = ref(false)
  const preferenceError = ref<string | null>(null)

  const now = ref(new Date())
  const hijriPayload = ref<HijriPayload | null>(null)
  const fastingPayload = ref<FastingPayload | null>(null)
  const calendarForDate = ref<string | null>(null)
  const calendarError = ref<string | null>(null)

  const adzanLastPlayed = ref<string | null>(null)
  const lastAdzanError = ref<string | null>(null)
  const adzanNotice = ref<string | null>(null)

  let timer: number | null = null
  let initPromise: Promise<void> | null = null
  let scheduleRequest = 0
  let scheduleLoadingKey: string | null = null

  const selectedCity = computed<City | null>(() => prefs.prayerCity)
  const timeZone = computed(() => selectedCity.value?.timezone ?? DEFAULT_TIMEZONE)
  const todayDate = computed(() => zonedDate(now.value, timeZone.value))

  const allDays = computed(() =>
    mergeDays(Object.values(schedules.value).map((schedule) => schedule.days ?? [])),
  )

  const nextPrayer = computed<NextPrayer | null>(() => {
    const city = selectedCity.value

    if (!city) return null

    return findNextPrayer(now.value, city.timezone, allDays.value)
  })

  const countdown = computed(() => {
    const next = nextPrayer.value

    return next ? formatCountdown(Math.max(0, next.instant - now.value.getTime())) : null
  })

  const todaySchedule = computed(
    () => allDays.value.find((day) => day.date === todayDate.value) ?? null,
  )

  const tomorrowSchedule = computed(
    () => allDays.value.find((day) => day.date === addDays(todayDate.value, 1)) ?? null,
  )

  const scheduleNotice = computed(() => {
    for (const meta of Object.values(scheduleMetas.value)) {
      if (typeof meta.notice === 'string' && meta.notice.length > 0) return meta.notice
    }

    return null
  })

  const isStale = computed(() => Object.values(scheduleMetas.value).some((meta) => meta.stale))

  const hijri = computed<HijriParts>(
    () => hijriPayload.value?.hijri ?? toHijri(todayDate.value, prefs.hijriOffset),
  )

  const showFastingBanner = computed(() => {
    const reminder = fastingPayload.value?.reminder_tonight

    if (!reminder) return false

    return shouldShowFastingReminder(now.value, timeZone.value, allDays.value, reminder)
  })

  const fastingBannerMessage = computed(() => fastingPayload.value?.reminder_tonight.message ?? null)

  function isNavigatorOffline(): boolean {
    return typeof navigator !== 'undefined' && navigator.onLine === false
  }

  // -------------------------------------------------------------------------
  // Daftar kota
  // -------------------------------------------------------------------------

  async function loadCities(force = false): Promise<void> {
    if (citiesLoading.value || (citiesLoaded.value && !force)) return

    citiesLoading.value = true
    citiesError.value = null

    try {
      const response = await api.get<City[]>('/cities')
      const list = Array.isArray(response.data) ? response.data : []
      const metaProvinces = response.meta?.provinces
      const provinceList = Array.isArray(metaProvinces)
        ? metaProvinces.map((value) => String(value))
        : Array.from(new Set(list.map((city) => city.province))).sort()

      cities.value = list
      provinces.value = provinceList
      citiesLoaded.value = true

      try {
        await putDataset<CitiesDataset>({
          name: 'cities',
          version: new Date().toISOString().slice(0, 10),
          checksum: null,
          data: { cities: list, provinces: provinceList },
          saved_at: new Date().toISOString(),
        })
      } catch {
        // Cache kota opsional; daftar tetap tampil dari memori.
      }
    } catch {
      const cached = await getDataset<CitiesDataset>('cities')

      if (cached && Array.isArray(cached.data?.cities) && cached.data.cities.length > 0) {
        cities.value = cached.data.cities
        provinces.value = cached.data.provinces ?? []
        citiesLoaded.value = true
        citiesError.value = 'Mode offline: menampilkan daftar kota tersimpan.'
      } else {
        citiesError.value = 'Tidak dapat memuat daftar kota. Periksa koneksi lalu coba lagi.'
      }
    } finally {
      citiesLoading.value = false
    }
  }

  // -------------------------------------------------------------------------
  // Preferensi kota (FR-PRY-02)
  // -------------------------------------------------------------------------

  async function pushPreference(code: string): Promise<boolean> {
    if (!auth.isAuthenticated) return true

    preferenceSyncing.value = true
    preferenceError.value = null

    try {
      const response = await api.put<{ city: City }>('/me/prayer-preference', { city: code })
      auth.prayerPreference = response.data?.city ?? auth.prayerPreference

      return true
    } catch {
      preferenceError.value =
        'Pilihan kota tersimpan di perangkat, tetapi gagal disinkronkan ke akun. Coba lagi saat online.'

      return false
    } finally {
      preferenceSyncing.value = false
    }
  }

  /** Pulihkan preferensi kota akun saat login; guest tetap memakai pilihan lokal. */
  async function syncPreferenceFromAuth(): Promise<void> {
    if (!auth.isAuthenticated) return

    const serverCity = auth.prayerPreference

    if (serverCity) {
      if (prefs.prayerCity?.code !== serverCity.code) {
        prefs.setPrayerCity(serverCity)
        schedules.value = {}
        scheduleMetas.value = {}
        scheduleCityCode.value = null
        scheduleError.value = null
        now.value = new Date()
        await Promise.all([loadSchedule(), loadCalendar()])
      }

      return
    }

    if (prefs.prayerCity) {
      await pushPreference(prefs.prayerCity.code)

      if (schedules.value && Object.keys(schedules.value).length === 0) {
        await loadSchedule()
      }
    }
  }

  async function setCity(city: City | null): Promise<void> {
    prefs.setPrayerCity(city)
    schedules.value = {}
    scheduleMetas.value = {}
    scheduleCityCode.value = null
    scheduleError.value = null
    now.value = new Date()

    if (!city) {
      scheduleRequest += 1
      scheduleLoading.value = false
      scheduleLoadingKey = null
      hijriPayload.value = null
      fastingPayload.value = null
      calendarForDate.value = null
      return
    }

    const syncTask = auth.isAuthenticated ? pushPreference(city.code) : Promise.resolve(true)

    await Promise.all([loadSchedule(), loadCalendar(), syncTask])
  }

  // -------------------------------------------------------------------------
  // Jadwal sholat (FR-PRY-01, FR-PRY-03)
  // -------------------------------------------------------------------------

  async function applyCachedMonth(
    city: City,
    month: string,
    notice: string | null,
    isCurrent: () => boolean = () => selectedCity.value?.code === city.code,
  ): Promise<boolean> {
    const cached = await getPrayerScheduleCache(`${city.code}:${month}`)

    if (!cached || !isCurrent()) return false

    const payload = cached.payload as PrayerSchedulePayload

    if (!payload || !Array.isArray(payload.days)) return false

    const baseMeta = normalizeMeta(cached.meta)

    schedules.value = { ...schedules.value, [month]: payload }
    scheduleMetas.value = {
      ...scheduleMetas.value,
      [month]: {
        ...baseMeta,
        source: 'cache',
        cached: true,
        stale: true,
        fetched_at: baseMeta.fetched_at || cached.saved_at,
        notice,
      },
    }

    return true
  }

  async function loadSchedule(): Promise<void> {
    const city = selectedCity.value

    if (!city) {
      scheduleRequest += 1
      scheduleLoading.value = false
      scheduleLoadingKey = null
      schedules.value = {}
      scheduleMetas.value = {}
      scheduleError.value = null
      scheduleCityCode.value = null
      return
    }

    if (scheduleLoading.value && scheduleLoadingKey === city.code && scheduleCityCode.value === city.code) {
      return
    }

    const requestId = ++scheduleRequest
    scheduleLoading.value = true
    scheduleLoadingKey = city.code

    if (scheduleCityCode.value !== city.code) {
      schedules.value = {}
      scheduleMetas.value = {}
      scheduleCityCode.value = city.code
    }

    const isCurrent = (): boolean =>
      requestId === scheduleRequest && selectedCity.value?.code === city.code

    const errors: string[] = []

    try {
      const months = targetMonths(new Date(), city.timezone)

      for (const month of months) {
        if (!isCurrent()) return

        if (isNavigatorOffline()) {
          const hasCache = await applyCachedMonth(city, month, 'Menampilkan jadwal tersimpan.', isCurrent)

          if (!isCurrent()) return

          if (!hasCache) {
            errors.push(`Mode offline: jadwal bulan ${month} belum tersimpan di perangkat.`)
          }

          continue
        }

        try {
          const response = await api.get<PrayerSchedulePayload>('/prayer-schedules', {
            city: city.code,
            month,
          })

          if (!isCurrent()) return

          const meta = normalizeMeta(response.meta)

          schedules.value = { ...schedules.value, [month]: response.data }
          scheduleMetas.value = { ...scheduleMetas.value, [month]: meta }

          try {
            await putPrayerScheduleCache({
              key: `${city.code}:${month}`,
              city_code: city.code,
              month,
              payload: response.data,
              meta,
              saved_at: new Date().toISOString(),
            })
          } catch {
            // Cache IndexedDB opsional; jadwal sudah tersedia di memori.
          }
        } catch (caught) {
          if (!isCurrent()) return

          const hasCache = await applyCachedMonth(city, month, 'Menampilkan jadwal tersimpan.', isCurrent)

          if (!isCurrent()) return

          if (!hasCache) {
            if (caught instanceof ApiError) {
              errors.push(
                caught.code === 'CITY_NOT_FOUND'
                  ? 'Kota tidak ditemukan. Pilih ulang kota.'
                  : caught.message,
              )
            } else {
              errors.push(`Jadwal bulan ${month} belum tersedia. Periksa koneksi lalu coba lagi.`)
            }
          }
        }
      }
    } finally {
      if (requestId === scheduleRequest) {
        if (selectedCity.value?.code === city.code) {
          scheduleError.value = errors.length > 0 ? errors.join(' ') : null
        }

        scheduleLoading.value = false
        scheduleLoadingKey = null
      }
    }
  }

  // -------------------------------------------------------------------------
  // Hijriah dan puasa (FR-PRY-05..07, BR-12)
  // -------------------------------------------------------------------------

  async function loadCalendar(): Promise<void> {
    const date = todayDate.value

    calendarForDate.value = date

    const applyLocal = (): void => {
      hijriPayload.value = {
        gregorian: date,
        hijri: toHijri(date, prefs.hijriOffset),
        offset: prefs.hijriOffset,
        source: 'tabular-kuwaiti',
        offset_source: 'local-cache',
      }
      fastingPayload.value = buildLocalFasting(date, prefs.hijriOffset)
    }

    if (isNavigatorOffline()) {
      applyLocal()
      calendarError.value = null

      return
    }

    try {
      const [hijriResponse, fastingResponse] = await Promise.all([
        api.get<HijriPayload>('/calendar/hijri', { date }),
        api.get<FastingPayload>('/calendar/fasting', { date }),
      ])

      if (todayDate.value !== date) return

      hijriPayload.value = hijriResponse.data
      fastingPayload.value = fastingResponse.data
      calendarError.value = null

      if (prefs.hijriOffset !== hijriResponse.data.offset) {
        prefs.setHijriOffset(hijriResponse.data.offset)
      }
    } catch {
      if (todayDate.value !== date) return

      applyLocal()
    }
  }

  // -------------------------------------------------------------------------
  // Jam, countdown, dan adzan (FR-PRY-04)
  // -------------------------------------------------------------------------

  function tick(date: Date = new Date()): void {
    now.value = date

    if (calendarForDate.value !== null && calendarForDate.value !== todayDate.value) {
      void loadCalendar()
    }

    const city = selectedCity.value

    if (!prefs.adzanEnabled || !city || allDays.value.length === 0) return

    const due = findDuePrayer(date, city.timezone, allDays.value, ADZAN_WINDOW_MS)

    if (!due) return

    const key = `${due.date}:${due.key}`

    if (adzanLastPlayed.value === key) return

    adzanLastPlayed.value = key
    lastAdzanError.value = null

    void playAdzanAudio().then((played) => {
      if (!played) {
        // Izinkan percobaan ulang pada ketukan berikutnya (mis. setelah pengguna mengetuk layar).
        adzanLastPlayed.value = null
        lastAdzanError.value =
          'Suara adzan tidak dapat diputar. Pastikan suara perangkat aktif lalu coba bunyikan lagi.'
      }
    })
  }

  function startClock(): void {
    if (typeof window === 'undefined') return
    if (timer !== null) return

    tick()
    timer = window.setInterval(() => tick(), 1000)
  }

  function stopClock(): void {
    if (timer !== null && typeof window !== 'undefined') {
      window.clearInterval(timer)
    }

    timer = null
  }

  function setAdzanEnabled(value: boolean): void {
    prefs.setAdzanEnabled(value)
    lastAdzanError.value = null

    if (value) {
      // Unlock autoplay pada gesture pengguna ini; pemutaran terjadwal nanti
      // memakai elemen audio yang sama sehingga tidak diblokir peramban.
      void primeAdzanAudio()
      adzanNotice.value =
        'Suara adzan aktif. Berbunyi saat aplikasi terbuka; tidak bersuara saat aplikasi ditutup.'
    } else {
      stopAdzanAudio()
      adzanNotice.value = 'Suara adzan dimatikan.'
    }
  }

  async function replayAdzan(): Promise<boolean> {
    lastAdzanError.value = null
    const played = await playAdzanAudio()

    if (!played) {
      lastAdzanError.value =
        'Suara adzan tidak dapat diputar. Pastikan suara perangkat aktif lalu coba bunyikan lagi.'
    }

    return played
  }

  // -------------------------------------------------------------------------
  // Siklus hidup
  // -------------------------------------------------------------------------

  function initialize(): Promise<void> {
    if (initPromise) return initPromise

    initPromise = (async () => {
      await loadCities()
      await syncPreferenceFromAuth()
      await Promise.all([loadSchedule(), loadCalendar()])
    })().finally(() => {
      initPromise = null
    })

    return initPromise
  }

  function resetMemory(): void {
    initPromise = null
    scheduleRequest += 1
    scheduleLoading.value = false
    scheduleLoadingKey = null
    cities.value = []
    provinces.value = []
    citiesLoaded.value = false
    citiesError.value = null
    schedules.value = {}
    scheduleMetas.value = {}
    scheduleCityCode.value = null
    scheduleError.value = null
    preferenceError.value = null
    hijriPayload.value = null
    fastingPayload.value = null
    calendarForDate.value = null
    calendarError.value = null
    adzanLastPlayed.value = null
    lastAdzanError.value = null
    adzanNotice.value = null
    stopAdzanAudio()
  }

  return {
    cities,
    provinces,
    citiesLoading,
    citiesLoaded,
    citiesError,
    schedules,
    scheduleMetas,
    scheduleLoading,
    scheduleError,
    preferenceSyncing,
    preferenceError,
    now,
    hijriPayload,
    fastingPayload,
    calendarError,
    adzanLastPlayed,
    lastAdzanError,
    adzanNotice,
    selectedCity,
    timeZone,
    todayDate,
    allDays,
    nextPrayer,
    countdown,
    todaySchedule,
    tomorrowSchedule,
    scheduleNotice,
    isStale,
    hijri,
    showFastingBanner,
    fastingBannerMessage,
    loadCities,
    syncPreferenceFromAuth,
    setCity,
    loadSchedule,
    loadCalendar,
    tick,
    startClock,
    stopClock,
    setAdzanEnabled,
    replayAdzan,
    initialize,
    resetMemory,
  }
})
