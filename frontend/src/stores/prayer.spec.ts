import 'fake-indexeddb/auto'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@/api/client', async () => {
  const actual = await vi.importActual<typeof import('@/api/client')>('@/api/client')

  return {
    ...actual,
    api: {
      get: vi.fn(),
      post: vi.fn(),
      put: vi.fn(),
      patch: vi.fn(),
      delete: vi.fn(),
    },
  }
})

vi.mock('@/lib/adzan', () => ({
  playAdzanAudio: vi.fn(async () => true),
  primeAdzanAudio: vi.fn(async () => true),
  stopAdzanAudio: vi.fn(),
}))

import { api } from '@/api/client'
import { playAdzanAudio, primeAdzanAudio } from '@/lib/adzan'
import { deleteOfflineDb, getPrayerScheduleCache } from '@/lib/idb'
import { prayerInstant } from '@/lib/prayer'
import { useAuthStore } from './auth'
import { usePrayerStore } from './prayer'
import { PREFS_STORAGE_KEY, usePrefsStore } from './prefs'
import type { City } from '@/types/ibadah'

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
  put: ReturnType<typeof vi.fn>
}
const mockedPlay = playAdzanAudio as unknown as ReturnType<typeof vi.fn>
const mockedPrime = primeAdzanAudio as unknown as ReturnType<typeof vi.fn>

const tegal: City = {
  id: 1,
  code: 'c-tegal',
  province: 'Jawa Tengah',
  name: 'Kota Tegal',
  timezone: 'Asia/Jakarta',
  zone: 'WIB',
}

const makassar: City = {
  id: 2,
  code: 'c-makassar',
  province: 'Sulawesi Selatan',
  name: 'Kota Makassar',
  timezone: 'Asia/Makassar',
  zone: 'WITA',
}

const fixedDays: Record<string, unknown[]> = {
  '2026-12': [
    {
      date: '2026-12-31',
      imsak: '04:00',
      fajr: '04:15',
      sunrise: '05:30',
      dhuhr: '11:45',
      asr: '15:15',
      maghrib: '18:00',
      isha: '19:15',
      source: 'equran.id',
    },
  ],
  '2027-01': [
    {
      date: '2027-01-01',
      imsak: '04:00',
      fajr: '04:16',
      sunrise: '05:31',
      dhuhr: '11:46',
      asr: '15:16',
      maghrib: '18:01',
      isha: '19:16',
      source: 'equran.id',
    },
  ],
}

function makeUser() {
  return {
    id: 7,
    username: 'budi',
    name: 'Budi Santoso',
    role: 'user' as const,
    gender: 'L' as const,
    must_change_password: false,
    pending_group_id: null,
    planned_join_date: null,
    deactivated_at: null,
    created_at: '2026-01-01 00:00:00',
    updated_at: '2026-01-01 00:00:00',
  }
}

function installApi(): void {
  mockedApi.get.mockImplementation(async (path: string, query?: Record<string, string>) => {
    if (path === '/cities') {
      return {
        data: [tegal, makassar],
        meta: {
          total: 2,
          provinces: ['Jawa Tengah', 'Sulawesi Selatan'],
          source: 'equran.id',
        },
      }
    }

    if (path === '/prayer-schedules') {
      const city = query?.city === 'c-makassar' ? makassar : tegal
      const month = query?.month ?? '2026-12'

      return {
        data: { city, month, days: fixedDays[month] ?? [] },
        meta: {
          provider: 'equran.id',
          source: 'provider',
          cached: false,
          stale: false,
          fetched_at: '2026-12-31T00:00:00.000Z',
          notice: null,
        },
      }
    }

    if (path === '/calendar/hijri') {
      return {
        data: {
          gregorian: '2026-12-31',
          hijri: {
            day: 11,
            month: 7,
            year: 1448,
            month_name: 'Rajab',
            formatted: '11 Rajab 1448 H',
          },
          offset: 0,
          source: 'tabular-kuwaiti',
          offset_source: 'app_settings.hijri_offset',
        },
      }
    }

    if (path === '/calendar/fasting') {
      const hijri = {
        day: 11,
        month: 7,
        year: 1448,
        month_name: 'Rajab',
        formatted: '11 Rajab 1448 H',
      }

      return {
        data: {
          date: '2026-12-31',
          offset: 0,
          source: 'tabular-kuwaiti',
          today: {
            date: '2026-12-31',
            weekday: 4,
            weekday_name: 'Kamis',
            hijri,
            is_excluded: false,
            exclusion_reasons: [],
            is_fasting_day: true,
            reasons: ['senin_kamis'],
          },
          tomorrow: {
            date: '2027-01-01',
            weekday: 5,
            weekday_name: 'Jumat',
            hijri,
            is_excluded: false,
            exclusion_reasons: [],
            is_fasting_day: false,
            reasons: [],
          },
          reminder_tonight: {
            show: false,
            target_date: '2027-01-01',
            hijri,
            reasons: [],
            message: null,
          },
        },
      }
    }

    throw new Error(`Unexpected GET ${path}`)
  })

  mockedApi.put.mockImplementation(async (path: string, body: { city?: string }) => {
    if (path !== '/me/prayer-preference') throw new Error(`Unexpected PUT ${path}`)

    return { data: { city: body.city === 'c-makassar' ? makassar : tegal } }
  })
}

beforeEach(async () => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  localStorage.clear()
  await deleteOfflineDb()
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-12-31T15:30:00Z'))
})

afterEach(async () => {
  vi.useRealTimers()
  await deleteOfflineDb()
})

describe('jadwal sholat, countdown, Hijriah, dan adzan (FR-PRY-01..07)', () => {
  it('UAT-01: guest switches Tegal to Makassar at 23:30 and countdown changes to Subuh tomorrow', async () => {
    installApi()
    const prayer = usePrayerStore()
    const prefs = usePrefsStore()

    await prayer.initialize()
    expect(prayer.provinces).toEqual(['Jawa Tengah', 'Sulawesi Selatan'])

    await prayer.setCity(tegal)

    expect(prayer.selectedCity?.zone).toBe('WIB')
    expect(prayer.timeZone).toBe('Asia/Jakarta')
    expect(prayer.nextPrayer?.key).toBe('fajr')
    expect(prayer.nextPrayer?.date).toBe('2027-01-01')
    expect(prayer.countdown).toBe('05:46:00')
    expect(prayer.scheduleNotice).toBeNull()
    expect(mockedApi.put).not.toHaveBeenCalled()
    expect(JSON.parse(localStorage.getItem(PREFS_STORAGE_KEY) ?? '{}').prayerCity.code).toBe(
      'c-tegal',
    )
    expect(await getPrayerScheduleCache('c-tegal:2026-12')).not.toBeNull()
    expect(await getPrayerScheduleCache('c-tegal:2027-01')).not.toBeNull()

    await prayer.setCity(makassar)

    expect(prayer.selectedCity?.code).toBe('c-makassar')
    expect(prayer.timeZone).toBe('Asia/Makassar')
    expect(prayer.nextPrayer).toMatchObject({
      key: 'fajr',
      label: 'Subuh',
      date: '2027-01-01',
      time: '04:16',
      isTomorrow: true,
    })
    expect(prayer.countdown).toBe('04:46:00')
    expect(prayer.countdown).not.toBe('05:46:00')
    expect(mockedApi.get).toHaveBeenCalledWith('/prayer-schedules', {
      city: 'c-makassar',
      month: '2026-12',
    })
    expect(mockedApi.get).toHaveBeenCalledWith('/prayer-schedules', {
      city: 'c-makassar',
      month: '2027-01',
    })

    // Pilihan tamu tersimpan lokal (bukan preferensi server).
    expect(JSON.parse(localStorage.getItem(PREFS_STORAGE_KEY) ?? '{}').prayerCity.code).toBe(
      'c-makassar',
    )
    expect(prefs.prayerCity?.timezone).toBe('Asia/Makassar')
    expect(mockedApi.put).not.toHaveBeenCalled()
  })

  it('loads the new city even when the previous city fetch is still in flight', async () => {
    installApi()
    const prayer = usePrayerStore()
    const originalGet = mockedApi.get.getMockImplementation()!

    await prayer.initialize()

    let resolveTegal: (value: unknown) => void = () => undefined
    let tegalCalls = 0

    mockedApi.get.mockImplementation(async (path: string, query?: Record<string, string>) => {
      if (path === '/prayer-schedules' && query?.city === 'c-tegal') {
        tegalCalls += 1

        if (tegalCalls === 1) {
          return new Promise((resolve) => {
            resolveTegal = resolve
          })
        }
      }

      return originalGet(path, query)
    })

    const firstCity = prayer.setCity(tegal)

    await vi.waitFor(() => {
      expect(tegalCalls).toBe(1)
    })

    await prayer.setCity(makassar)

    expect(prayer.selectedCity?.code).toBe('c-makassar')
    expect(prayer.nextPrayer?.time).toBe('04:16')

    resolveTegal({
      data: {
        city: tegal,
        month: '2026-12',
        days: [
          {
            ...(fixedDays['2026-12'][0] as Record<string, string>),
            fajr: '05:59',
          },
        ],
      },
      meta: { source: 'provider', fetched_at: '2026-12-31T00:00:00.000Z' },
    })

    await firstCity

    // Respons kota lama tidak boleh menimpa jadwal kota yang baru dipilih.
    expect(prayer.selectedCity?.code).toBe('c-makassar')
    expect(prayer.nextPrayer?.time).toBe('04:16')
    expect(prayer.scheduleError).toBeNull()
  })

  it('unlocks adzan audio on the enabling gesture (FR-PRY-04)', async () => {
    installApi()
    const prayer = usePrayerStore()

    await prayer.initialize()
    prayer.setAdzanEnabled(true)

    expect(mockedPrime).toHaveBeenCalledTimes(1)
  })

  it('falls back to the device cache with the official notice when the provider fails', async () => {
    installApi()
    const prayer = usePrayerStore()

    await prayer.initialize()
    await prayer.setCity(makassar)

    expect(prayer.scheduleNotice).toBeNull()
    expect(prayer.isStale).toBe(false)

    mockedApi.get.mockImplementation(async (path: string) => {
      if (path === '/prayer-schedules') throw new Error('provider down')
      throw new Error('offline')
    })

    await prayer.loadSchedule()

    expect(prayer.scheduleError).toBeNull()
    expect(prayer.scheduleNotice).toBe('Menampilkan jadwal tersimpan.')
    expect(prayer.isStale).toBe(true)
    expect(prayer.nextPrayer?.key).toBe('fajr')
    expect(prayer.nextPrayer?.date).toBe('2027-01-01')
    expect(prayer.countdown).toBe('04:46:00')
  })

  it('saves the city preference to the server for a logged-in user', async () => {
    installApi()
    const auth = useAuthStore()
    auth.user = makeUser()
    const prayer = usePrayerStore()

    await prayer.initialize()
    expect(mockedApi.put).not.toHaveBeenCalled()

    await prayer.setCity(makassar)

    expect(mockedApi.put).toHaveBeenCalledWith('/me/prayer-preference', {
      city: 'c-makassar',
    })
    expect(auth.prayerPreference?.code).toBe('c-makassar')
    expect(prayer.preferenceError).toBeNull()
    expect(prayer.preferenceSyncing).toBe(false)
  })

  it('restores the server city preference on another device', async () => {
    installApi()
    const auth = useAuthStore()
    auth.user = makeUser()
    auth.prayerPreference = tegal
    const prayer = usePrayerStore()
    const prefs = usePrefsStore()

    await prayer.initialize()

    expect(prefs.prayerCity?.code).toBe('c-tegal')
    expect(prayer.selectedCity?.code).toBe('c-tegal')
    expect(prayer.timeZone).toBe('Asia/Jakarta')
    expect(prayer.nextPrayer?.key).toBe('fajr')
    expect(prayer.nextPrayer?.date).toBe('2027-01-01')
    expect(mockedApi.put).not.toHaveBeenCalled()
  })

  it('plays adzan once per prayer within the window only when enabled', async () => {
    installApi()
    const prayer = usePrayerStore()
    const prefs = usePrefsStore()

    await prayer.initialize()
    await prayer.setCity(makassar)

    prefs.setAdzanEnabled(true)
    mockedPlay.mockResolvedValue(true)
    mockedPlay.mockClear()

    const ishaInstant = prayerInstant('2026-12-31', '19:15', 'Asia/Makassar') as number

    prayer.tick(new Date(ishaInstant + 5_000))

    expect(mockedPlay).toHaveBeenCalledTimes(1)
    expect(prayer.adzanLastPlayed).toBe('2026-12-31:isha')

    prayer.tick(new Date(ishaInstant + 10_000))
    expect(mockedPlay).toHaveBeenCalledTimes(1)

    prefs.setAdzanEnabled(false)
    const dhuhrInstant = prayerInstant('2026-12-31', '11:45', 'Asia/Makassar') as number
    prayer.tick(new Date(dhuhrInstant + 5_000))
    expect(mockedPlay).toHaveBeenCalledTimes(1)

    prefs.setAdzanEnabled(true)
    mockedPlay.mockResolvedValueOnce(false)
    const fajrInstant = prayerInstant('2026-12-31', '04:15', 'Asia/Makassar') as number
    prayer.tick(new Date(fajrInstant + 5_000))

    await vi.waitFor(() => {
      expect(prayer.lastAdzanError).toContain('tidak dapat diputar')
    })
    expect(prayer.adzanLastPlayed).toBeNull()
  })

  it('shows the Hijri date returned by the server', async () => {
    installApi()
    const prayer = usePrayerStore()

    await prayer.initialize()

    expect(prayer.hijri.formatted).toBe('11 Rajab 1448 H')
  })
})
