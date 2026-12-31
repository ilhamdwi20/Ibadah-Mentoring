import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { api, ApiError } from '@/api/client'
import {
  clearOfflineCache as clearOfflineCacheData,
  getDataset,
  putDataset,
  type StoredDataset,
} from '@/lib/idb'
import type {
  DatasetVersionInfo,
  DhikrDataset,
  DhikrItem,
  DhikrType,
  MetaVersionPayload,
  QuranAyah,
  QuranDataset,
  QuranJuzInfo,
  QuranJuzPayload,
  QuranSurahDetail,
  QuranSurahSummary,
} from '@/types/ibadah'

/**
 * Sinkronisasi konten ibadah ke IndexedDB (FR-QRN-01..05, UAT-02, UAT-08).
 *
 * Saat online, `/meta/version` dibandingkan dengan versi tersimpan. Bila
 * `content_version` naik (atau checksum berubah), seluruh dataset diunduh
 * ulang dan rekaman lama diganti utuh dalam satu transaksi. Saat offline,
 * pembaca memakai dataset tersimpan.
 */

type QuranStored = StoredDataset<QuranDataset> & {
  juz_version?: string | null
  juz_checksum?: string | null
}

type ContentKind = "Al-Qur'an" | 'dzikir'

const SYNC_CONCURRENCY = 4

async function mapLimit<T, R>(
  items: T[],
  limit: number,
  worker: (item: T) => Promise<R>,
): Promise<R[]> {
  const results: R[] = new Array<R>(items.length)
  let cursor = 0

  async function run(): Promise<void> {
    while (cursor < items.length) {
      const index = cursor
      cursor += 1
      results[index] = await worker(items[index])
    }
  }

  const workers = Array.from({ length: Math.min(limit, items.length) }, () => run())
  await Promise.all(workers)

  return results
}

function lookupError(kind: ContentKind, caught: unknown, offline: boolean): Error {
  if (caught instanceof ApiError) {
    return new Error(caught.message)
  }

  if (offline) {
    return new Error(`Data ${kind} belum tersedia offline. Sambungkan internet untuk mengunduh.`)
  }

  return new Error(`Tidak dapat memuat data ${kind}. Periksa koneksi lalu coba lagi.`)
}

function describeSyncError(caught: unknown): string {
  if (caught instanceof ApiError) return caught.message
  if (caught instanceof Error && caught.message) return caught.message

  return 'kesalahan tidak diketahui'
}

export const useContentStore = defineStore('content', () => {
  const quran = ref<QuranStored | null>(null)
  const dhikr = ref<StoredDataset<DhikrDataset> | null>(null)
  const versions = ref<Record<string, DatasetVersionInfo>>({})
  const loaded = ref(false)
  const syncing = ref(false)
  const checking = ref(false)
  const error = ref<string | null>(null)
  const lastCheckedAt = ref<string | null>(null)
  const isOffline = ref(typeof navigator !== 'undefined' && navigator.onLine === false)

  let loadPromise: Promise<void> | null = null
  let syncPromise: Promise<boolean> | null = null
  let generation = 0

  const quranVersion = computed(() => quran.value?.version ?? null)
  const dhikrVersion = computed(() => dhikr.value?.version ?? null)
  const hasOfflineQuran = computed(() => quran.value !== null)

  async function ensureLoaded(): Promise<void> {
    if (loaded.value) return

    if (!loadPromise) {
      const currentGeneration = generation
      loadPromise = Promise.all([
        getDataset<QuranDataset>('quran') as Promise<QuranStored | null>,
        getDataset<DhikrDataset>('dhikr'),
      ])
        .then(([storedQuran, storedDhikr]) => {
          if (currentGeneration !== generation) return

          if (quran.value === null && storedQuran && storedQuran.data) {
            quran.value = storedQuran
          }

          if (dhikr.value === null && storedDhikr && storedDhikr.data) {
            dhikr.value = storedDhikr
          }

          loaded.value = true
        })
        .finally(() => {
          loadPromise = null
        })
    }

    await loadPromise
  }

  function quranMatches(
    stored: QuranStored | null,
    meta: DatasetVersionInfo,
    juzMeta: DatasetVersionInfo | null | undefined,
  ): boolean {
    if (!stored) return false

    return (
      stored.version === meta.version &&
      stored.checksum === meta.checksum &&
      (stored.juz_version ?? null) === (juzMeta?.version ?? null) &&
      (stored.juz_checksum ?? null) === (juzMeta?.checksum ?? null)
    )
  }

  function dhikrMatches(stored: StoredDataset<DhikrDataset> | null, meta: DatasetVersionInfo): boolean {
    return stored !== null && stored.version === meta.version && stored.checksum === meta.checksum
  }

  async function downloadQuran(
    meta: DatasetVersionInfo,
    juzMeta: DatasetVersionInfo | null | undefined,
  ): Promise<QuranStored> {
    const listResponse = await api.get<QuranSurahSummary[]>('/quran/surahs')
    const summaries = Array.isArray(listResponse.data) ? listResponse.data : []

    if (summaries.length === 0) {
      throw new Error('daftar surah kosong')
    }

    const juzNumbers = Array.from({ length: 30 }, (_, index) => index + 1)
    const juzResults = await mapLimit(juzNumbers, SYNC_CONCURRENCY, async (juz) => {
      const response = await api.get<QuranJuzPayload>(`/quran/juz/${juz}`)

      return { juz, response }
    })

    const ayahsBySurah = new Map<number, QuranAyah[]>()
    const juzInfos: QuranJuzInfo[] = []
    let total = 0

    for (const { juz, response } of juzResults) {
      const ayahs = Array.isArray(response.data?.ayahs) ? response.data.ayahs : []

      if (ayahs.length === 0) {
        throw new Error(`data juz ${juz} kosong`)
      }

      juzInfos.push({
        juz,
        start: { surah: ayahs[0].surah, ayah: ayahs[0].ayah },
        ayah_count: ayahs.length,
      })
      total += ayahs.length

      for (const ayah of ayahs) {
        const list = ayahsBySurah.get(ayah.surah) ?? []
        list.push(ayah)
        ayahsBySurah.set(ayah.surah, list)
      }
    }

    if (total === 0) {
      throw new Error('data ayat kosong')
    }

    const surahs: QuranSurahDetail[] = summaries.map((summary) => ({
      ...summary,
      ayahs: [...(ayahsBySurah.get(summary.nomor) ?? [])].sort((a, b) => a.ayah - b.ayah),
    }))

    return {
      name: 'quran',
      version: meta.version,
      checksum: meta.checksum ?? null,
      juz_version: juzMeta?.version ?? null,
      juz_checksum: juzMeta?.checksum ?? null,
      data: {
        surahs,
        juz: juzInfos,
        ayah_count: total,
        source: typeof listResponse.meta?.source === 'string' ? listResponse.meta.source : 'equran.id',
        juz_source: 'alquran.cloud',
      },
      saved_at: new Date().toISOString(),
    }
  }

  async function downloadDhikr(meta: DatasetVersionInfo): Promise<StoredDataset<DhikrDataset>> {
    const types: DhikrType[] = ['doa', 'matsurat', 'tasbih']
    const responses = await Promise.all(
      types.map((type) => api.get<DhikrItem[]>('/content/dhikr', { type })),
    )

    const data: DhikrDataset = {
      doa: Array.isArray(responses[0].data) ? responses[0].data : [],
      matsurat: Array.isArray(responses[1].data) ? responses[1].data : [],
      tasbih: Array.isArray(responses[2].data) ? responses[2].data : [],
    }

    if (data.doa.length + data.matsurat.length + data.tasbih.length === 0) {
      throw new Error('data dzikir kosong')
    }

    return {
      name: 'dhikr',
      version: meta.version,
      checksum: meta.checksum ?? null,
      data,
      saved_at: new Date().toISOString(),
    }
  }

  /** Periksa `/meta/version` lalu unduh dataset yang berubah. */
  function refresh(): Promise<boolean> {
    if (syncPromise) return syncPromise

    const currentGeneration = generation

    syncPromise = (async (): Promise<boolean> => {
      await ensureLoaded()
      syncing.value = true
      checking.value = true
      error.value = null

      try {
        const response = await api.get<MetaVersionPayload>('/meta/version')
        const datasets = response.data?.datasets ?? {}

        if (currentGeneration !== generation) return false

        versions.value = datasets
        isOffline.value = false
        lastCheckedAt.value = new Date().toISOString()

        const quranMeta = datasets.quran

        if (quranMeta && !quranMatches(quran.value, quranMeta, datasets.quran_juz)) {
          try {
            const record = await downloadQuran(quranMeta, datasets.quran_juz)

            if (currentGeneration !== generation) return false

            await putDataset(record)
            quran.value = record
          } catch (caught) {
            if (currentGeneration === generation) {
              error.value = `Gagal memperbarui data Al-Qur'an: ${describeSyncError(caught)}. Data tersimpan tetap dipakai.`
            }
          }
        }

        const dhikrMeta = datasets.dhikr

        if (dhikrMeta && !dhikrMatches(dhikr.value, dhikrMeta)) {
          try {
            const record = await downloadDhikr(dhikrMeta)

            if (currentGeneration !== generation) return false

            await putDataset(record)
            dhikr.value = record
          } catch (caught) {
            if (currentGeneration === generation) {
              error.value = `Gagal memperbarui data dzikir: ${describeSyncError(caught)}. Data tersimpan tetap dipakai.`
            }
          }
        }

        return currentGeneration === generation
      } catch {
        if (currentGeneration === generation) {
          isOffline.value = true
          error.value =
            'Tidak dapat memeriksa pembaruan konten. Mode offline memakai data tersimpan.'
        }

        return false
      } finally {
        syncing.value = false
        checking.value = false
        syncPromise = null
      }
    })()

    return syncPromise
  }

  async function listSurahs(): Promise<QuranSurahSummary[]> {
    await ensureLoaded()

    if (quran.value) {
      return quran.value.data.surahs.map((surah) => ({
        nomor: surah.nomor,
        name: surah.name,
        arabic_name: surah.arabic_name,
        translation: surah.translation,
        ayah_count: surah.ayah_count,
        revelation: surah.revelation,
      }))
    }

    try {
      const response = await api.get<QuranSurahSummary[]>('/quran/surahs')
      isOffline.value = false

      return Array.isArray(response.data) ? response.data : []
    } catch (caught) {
      throw lookupError("Al-Qur'an", caught, isOffline.value || (typeof navigator !== 'undefined' && !navigator.onLine))
    }
  }

  async function findSurah(nomor: number): Promise<QuranSurahDetail> {
    await ensureLoaded()

    const local = quran.value?.data.surahs.find((surah) => surah.nomor === nomor)

    if (local) return local

    try {
      const response = await api.get<QuranSurahDetail>(`/quran/surahs/${nomor}`)
      isOffline.value = false

      return response.data
    } catch (caught) {
      throw lookupError("Al-Qur'an", caught, isOffline.value || (typeof navigator !== 'undefined' && !navigator.onLine))
    }
  }

  async function findJuz(juz: number): Promise<QuranJuzPayload> {
    await ensureLoaded()

    if (quran.value) {
      const ayahs: QuranAyah[] = []

      for (const surah of quran.value.data.surahs) {
        for (const ayah of surah.ayahs) {
          if (ayah.juz === juz) {
            ayahs.push({ ...ayah, surah_name: ayah.surah_name ?? surah.name })
          }
        }
      }

      if (ayahs.length > 0) {
        ayahs.sort((a, b) => a.surah - b.surah || a.ayah - b.ayah)

        return { juz, ayahs }
      }
    }

    try {
      const response = await api.get<QuranJuzPayload>(`/quran/juz/${juz}`)
      isOffline.value = false

      return response.data
    } catch (caught) {
      if (quran.value && !(caught instanceof ApiError)) {
        throw new Error(`Data juz ${juz} tidak ditemukan pada salinan offline.`)
      }

      throw lookupError("Al-Qur'an", caught, isOffline.value || (typeof navigator !== 'undefined' && !navigator.onLine))
    }
  }

  async function listDhikr(type: DhikrType): Promise<DhikrItem[]> {
    await ensureLoaded()

    const local = dhikr.value?.data[type]

    if (local && local.length > 0) {
      return [...local].sort((a, b) => a.order - b.order || a.id - b.id)
    }

    try {
      const response = await api.get<DhikrItem[]>('/content/dhikr', { type })
      isOffline.value = false

      return Array.isArray(response.data)
        ? [...response.data].sort((a, b) => a.order - b.order || a.id - b.id)
        : []
    } catch (caught) {
      if (dhikr.value) return []

      throw lookupError('dzikir', caught, isOffline.value || (typeof navigator !== 'undefined' && !navigator.onLine))
    }
  }

  /** Hapus salinan offline di perangkat; data server tidak disentuh (FR-QRN-08). */
  async function clearLocalContent(): Promise<void> {
    generation += 1
    await clearOfflineCacheData()
    quran.value = null
    dhikr.value = null
    versions.value = {}
    error.value = null
    lastCheckedAt.value = null
    loaded.value = true
  }

  /** Bersihkan keadaan memori saat logout (dipanggil setelah SEC-10 cleanup). */
  function resetMemory(): void {
    generation += 1
    quran.value = null
    dhikr.value = null
    versions.value = {}
    loaded.value = false
    loadPromise = null
    error.value = null
    lastCheckedAt.value = null
    syncing.value = false
    checking.value = false
    syncPromise = null
  }

  function setOnline(value: boolean): void {
    isOffline.value = !value
  }

  return {
    quran,
    dhikr,
    versions,
    loaded,
    syncing,
    checking,
    error,
    lastCheckedAt,
    isOffline,
    quranVersion,
    dhikrVersion,
    hasOfflineQuran,
    ensureLoaded,
    refresh,
    listSurahs,
    findSurah,
    findJuz,
    listDhikr,
    clearLocalContent,
    resetMemory,
    setOnline,
  }
})
