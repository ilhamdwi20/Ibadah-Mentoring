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

import { api } from '@/api/client'
import { deleteOfflineDb, getDataset, type StoredDataset } from '@/lib/idb'
import { useContentStore } from './content'
import type { DhikrDataset, QuranDataset } from '@/types/ibadah'

type StoredQuran = StoredDataset<QuranDataset> & {
  juz_version?: string | null
  juz_checksum?: string | null
}

const mockedApi = api as unknown as {
  get: ReturnType<typeof vi.fn>
}

interface Fixtures {
  quranVersion: string
  quranChecksum: string
  juzVersion: string
  juzChecksum: string
  dhikrVersion: string
  dhikrChecksum: string
  ayahPrefix: string
}

function defaultFixtures(overrides: Partial<Fixtures> = {}): Fixtures {
  return {
    quranVersion: 'q2026.1',
    quranChecksum: 'qc1',
    juzVersion: 'j2026.1',
    juzChecksum: 'jc1',
    dhikrVersion: 'd2026.1',
    dhikrChecksum: 'dc1',
    ayahPrefix: 'ARAB',
    ...overrides,
  }
}

function metaResponse(fixtures: Fixtures | null) {
  const datasets = fixtures
    ? {
        quran: {
          version: fixtures.quranVersion,
          checksum: fixtures.quranChecksum,
          published_at: '2026-12-31 00:00:00',
        },
        quran_juz: {
          version: fixtures.juzVersion,
          checksum: fixtures.juzChecksum,
          published_at: '2026-12-31 00:00:00',
        },
        dhikr: {
          version: fixtures.dhikrVersion,
          checksum: fixtures.dhikrChecksum,
          published_at: '2026-12-31 00:00:00',
        },
      }
    : {}

  return { data: { api_version: '1.5.0-fase4', datasets }, meta: {} }
}

function surahSummaries() {
  return [
    {
      nomor: 1,
      name: 'Al-Fatihah',
      arabic_name: 'الفاتحة',
      translation: 'Pembukaan',
      ayah_count: 7,
      revelation: 'Makkiyah',
    },
  ]
}

function installApi(fixtures: Fixtures | null): void {
  mockedApi.get.mockImplementation(async (path: string, query?: Record<string, string>) => {
    if (path === '/meta/version') {
      return metaResponse(fixtures)
    }

    if (path === '/quran/surahs') {
      return {
        data: surahSummaries(),
        meta: { source: 'equran.id', total: 1 },
      }
    }

    if (path.startsWith('/quran/surahs/')) {
      return {
        data: {
          ...surahSummaries()[0],
          ayahs: [
            {
              surah: 1,
              ayah: 1,
              arabic: `${fixtures?.ayahPrefix ?? 'ARAB'}-1`,
              translation: 'Terjemah 1',
              latin: null,
              tafsir: null,
              juz: 1,
              page: 1,
              tajwid: null,
              audio_url: null,
            },
          ],
        },
        meta: { source: 'equran.id' },
      }
    }

    if (path.startsWith('/quran/juz/')) {
      const juz = Number(path.split('/').pop())

      return {
        data: {
          juz,
          ayahs: [
            {
              surah: 1,
              ayah: juz,
              arabic: `${fixtures?.ayahPrefix ?? 'ARAB'}-${juz}`,
              translation: `Terjemah ${juz}`,
              latin: null,
              tafsir: null,
              juz,
              page: 1,
              tajwid: null,
              audio_url: `https://cdn.example/ayat/${juz}.mp3`,
            },
          ],
        },
        meta: {},
      }
    }

    if (path === '/content/dhikr') {
      const type = query?.type

      if (type === 'doa') {
        return {
          data: [
            {
              id: 1,
              type: 'doa',
              variant: null,
              session: null,
              order: 1,
              title: 'Doa Uji',
              arabic: 'دعاء',
              translation: 'Doa uji',
              source: 'HR Uji',
              verified_by: 'Ust. Uji',
            },
          ],
        }
      }

      if (type === 'matsurat') {
        return {
          data: [
            {
              id: 2,
              type: 'matsurat',
              variant: 'sughro',
              session: 'pagi',
              order: 1,
              title: 'Dzikir pagi',
              arabic: 'ذكر',
              translation: 'Dzikir pagi',
              source: 'HR Muslim',
              verified_by: 'Ust. Uji',
            },
          ],
        }
      }

      return {
        data: [
          {
            id: 3,
            type: 'tasbih',
            variant: null,
            session: null,
            order: 1,
            title: 'Subhanallah',
            arabic: 'سبحان الله',
            translation: 'Maha Suci Allah',
            source: 'HR Muslim',
            verified_by: 'Ust. Uji',
          },
        ],
      }
    }

    throw new Error(`Unexpected API call: ${path}`)
  })
}

beforeEach(async () => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  await deleteOfflineDb()
})

afterEach(async () => {
  await deleteOfflineDb()
})

describe('sinkronisasi konten ibadah ke IndexedDB (FR-QRN-05, UAT-08)', () => {
  it('downloads quran and dhikr when content versions are published', async () => {
    installApi(defaultFixtures())
    const content = useContentStore()

    expect(await content.refresh()).toBe(true)

    expect(content.error).toBeNull()
    expect(content.quranVersion).toBe('q2026.1')
    expect(content.dhikrVersion).toBe('d2026.1')
    expect(content.hasOfflineQuran).toBe(true)
    expect(mockedApi.get).toHaveBeenCalledWith('/quran/surahs')
    expect(mockedApi.get).toHaveBeenCalledWith('/content/dhikr', { type: 'doa' })
    expect(mockedApi.get).toHaveBeenCalledWith('/content/dhikr', { type: 'matsurat' })
    expect(mockedApi.get).toHaveBeenCalledWith('/content/dhikr', { type: 'tasbih' })

    const storedQuran = await getDataset<QuranDataset>('quran') as StoredQuran | null
    expect(storedQuran?.version).toBe('q2026.1')
    expect(storedQuran?.checksum).toBe('qc1')
    expect(storedQuran?.juz_version).toBe('j2026.1')
    expect(storedQuran?.juz_checksum).toBe('jc1')
    expect(storedQuran?.data.surahs).toHaveLength(1)
    expect(storedQuran?.data.surahs[0].ayahs).toHaveLength(30)
    expect(storedQuran?.data.juz).toHaveLength(30)
    expect(storedQuran?.data.juz[0].start).toEqual({ surah: 1, ayah: 1 })
    expect(storedQuran?.data.ayah_count).toBe(30)

    const storedDhikr = await getDataset<DhikrDataset>('dhikr')
    expect(storedDhikr?.version).toBe('d2026.1')
    expect(storedDhikr?.data.doa[0].title).toBe('Doa Uji')
    expect(storedDhikr?.data.matsurat[0].variant).toBe('sughro')
    expect(storedDhikr?.data.tasbih[0].title).toBe('Subhanallah')

    expect(await content.listSurahs()).toHaveLength(1)
    expect((await content.findSurah(1)).ayahs[0].arabic).toBe('ARAB-1')
    expect((await content.findJuz(2)).ayahs[0].arabic).toBe('ARAB-2')
    expect((await content.listDhikr('doa'))[0].title).toBe('Doa Uji')
  })

  it('does not re-download when version and checksum are unchanged', async () => {
    installApi(defaultFixtures())
    const content = useContentStore()

    await content.refresh()
    mockedApi.get.mockClear()

    expect(await content.refresh()).toBe(true)
    expect(mockedApi.get).toHaveBeenCalledTimes(1)
    expect(mockedApi.get).toHaveBeenCalledWith('/meta/version')
    expect(content.syncing).toBe(false)
  })

  it('replaces the whole dataset when content_version rises (UAT-08)', async () => {
    const first = defaultFixtures()
    installApi(first)
    const content = useContentStore()
    await content.refresh()

    const updated = defaultFixtures({
      quranVersion: 'q2026.2',
      quranChecksum: 'qc2',
      ayahPrefix: 'BARU',
    })
    installApi(updated)

    expect(await content.refresh()).toBe(true)
    expect(content.quranVersion).toBe('q2026.2')
    expect(content.error).toBeNull()

    const stored = await getDataset<QuranDataset>('quran')
    expect(stored?.version).toBe('q2026.2')
    expect(stored?.checksum).toBe('qc2')
    expect(stored?.data.surahs[0].ayahs[0].arabic).toBe('BARU-1')
    expect(stored?.data.surahs[0].ayahs).toHaveLength(30)

    expect((await content.findSurah(1)).ayahs[0].arabic).toBe('BARU-1')
    expect((await content.findJuz(2)).ayahs[0].arabic).toBe('BARU-2')
    expect((await content.listSurahs())[0].name).toBe('Al-Fatihah')
  })

  it('keeps the previous copy and reports an error when updating a dataset fails', async () => {
    installApi(defaultFixtures())
    const content = useContentStore()
    await content.refresh()

    mockedApi.get.mockImplementation(async (path: string) => {
      if (path === '/meta/version') {
        return metaResponse(
          defaultFixtures({ quranVersion: 'q2026.2', quranChecksum: 'qc2' }),
        )
      }

      throw new Error('putus')
    })

    expect(await content.refresh()).toBe(true)
    expect(content.quranVersion).toBe('q2026.1')
    expect(content.error).toContain("Gagal memperbarui data Al-Qur'an")
    expect((await getDataset<QuranDataset>('quran'))?.version).toBe('q2026.1')
    expect((await content.findSurah(1)).ayahs[0].arabic).toBe('ARAB-1')
  })

  it('serves stored datasets offline when the version check fails', async () => {
    installApi(defaultFixtures())
    const content = useContentStore()
    await content.refresh()

    mockedApi.get.mockClear()
    mockedApi.get.mockRejectedValue(new Error('offline'))
    expect(await content.refresh()).toBe(false)
    expect(content.isOffline).toBe(true)
    expect(content.error).toContain('Mode offline')
    expect(content.quranVersion).toBe('q2026.1')

    expect(await content.listSurahs()).toHaveLength(1)
    expect((await content.findSurah(1)).ayahs[0].arabic).toBe('ARAB-1')
    expect((await content.findJuz(1)).ayahs[0].arabic).toBe('ARAB-1')
    expect((await content.listDhikr('matsurat'))[0].title).toBe('Dzikir pagi')
    expect(mockedApi.get).toHaveBeenCalledTimes(1)
  })

  it('shares one in-flight refresh between concurrent callers', async () => {
    const fixtures = defaultFixtures()
    installApi(fixtures)

    const content = useContentStore()
    const first = content.refresh()
    const second = content.refresh()

    // Pinia membungkus aksi sehingga setiap pemanggilan mengembalikan Promise
    // berbeda; yang penting hanya satu pemeriksaan versi yang berjalan.
    await Promise.all([first, second])

    const metaCalls = mockedApi.get.mock.calls.filter(([path]) => path === '/meta/version')
    expect(metaCalls).toHaveLength(1)
    expect(content.quranVersion).toBe('q2026.1')
  })

  it('uses API responses when no dataset version has been published', async () => {
    installApi(null)
    const content = useContentStore()

    expect(await content.refresh()).toBe(true)
    expect(content.quran).toBeNull()
    expect(content.dhikr).toBeNull()
    expect(await getDataset('quran')).toBeNull()

    const surahs = await content.listSurahs()
    expect(surahs[0].name).toBe('Al-Fatihah')
    expect(await content.findSurah(1)).toBeDefined()
    expect((await content.listDhikr('doa'))[0].title).toBe('Doa Uji')
  })

  it('clears the offline copy without calling the API (FR-QRN-08)', async () => {
    installApi(defaultFixtures())
    const content = useContentStore()
    await content.refresh()
    mockedApi.get.mockClear()

    await content.clearLocalContent()

    expect(mockedApi.get).not.toHaveBeenCalled()
    expect(content.quran).toBeNull()
    expect(content.quranVersion).toBeNull()
    expect(content.dhikrVersion).toBeNull()
    expect(await getDataset('quran')).toBeNull()
    expect(await getDataset('dhikr')).toBeNull()
    expect(content.error).toBeNull()
  })
})
