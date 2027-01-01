import 'fake-indexeddb/auto'
import { afterEach, describe, expect, it } from 'vitest'
import {
  clearOfflineCache,
  deleteOfflineDb,
  getDataset,
  getPrayerScheduleCache,
  putDataset,
  putPrayerScheduleCache,
  type StoredDataset,
} from './idb'

function record(version: string, data: unknown): StoredDataset<typeof data> {
  return {
    name: 'quran',
    version,
    checksum: `checksum-${version}`,
    data,
    saved_at: '2026-12-31T00:00:00.000Z',
  }
}

afterEach(async () => {
  await deleteOfflineDb()
})

describe('basis data offline IndexedDB (FR-QRN-05)', () => {
  it('stores and reads a whole dataset with its content_version', async () => {
    await putDataset(record('2026.1', { surahs: [1, 2] }))

    const stored = await getDataset<{ surahs: number[] }>('quran')

    expect(stored?.version).toBe('2026.1')
    expect(stored?.checksum).toBe('checksum-2026.1')
    expect(stored?.data).toEqual({ surahs: [1, 2] })
  })

  it('replaces the whole dataset when a new version is stored', async () => {
    await putDataset(record('2026.1', { surahs: [1, 2, 3] }))
    await putDataset(record('2026.2', { surahs: [9] }))

    const stored = await getDataset<{ surahs: number[] }>('quran')

    expect(stored?.version).toBe('2026.2')
    expect(stored?.data).toEqual({ surahs: [9] })
  })

  it('returns null for a missing dataset', async () => {
    expect(await getDataset('tidak-ada')).toBeNull()
  })

  it('caches prayer schedules per city and month', async () => {
    await putPrayerScheduleCache({
      key: 'c-makassar:2026-12',
      city_code: 'c-makassar',
      month: '2026-12',
      payload: { days: [{ date: '2026-12-31' }] },
      meta: { source: 'provider', stale: false },
      saved_at: '2026-12-31T00:00:00.000Z',
    })

    const stored = await getPrayerScheduleCache('c-makassar:2026-12')

    expect(stored?.month).toBe('2026-12')
    expect(stored?.payload).toEqual({ days: [{ date: '2026-12-31' }] })
    expect(await getPrayerScheduleCache('c-tegal:2026-12')).toBeNull()
  })

  it('clears offline cache without deleting the database or server data', async () => {
    await putDataset(record('2026.1', { surahs: [1] }))
    await putPrayerScheduleCache({
      key: 'c-makassar:2026-12',
      city_code: 'c-makassar',
      month: '2026-12',
      payload: {},
      meta: {},
      saved_at: '2026-12-31T00:00:00.000Z',
    })

    await clearOfflineCache()

    expect(await getDataset('quran')).toBeNull()
    expect(await getPrayerScheduleCache('c-makassar:2026-12')).toBeNull()

    // Basis data masih dapat dipakai untuk menyimpan ulang.
    await putDataset(record('2026.2', { surahs: [2] }))
    expect((await getDataset<{ surahs: number[] }>('quran'))?.version).toBe('2026.2')
  })

  it('deletes the offline database on logout (SEC-10)', async () => {
    await putDataset(record('2026.1', { surahs: [1] }))

    await deleteOfflineDb()

    expect(await getDataset('quran')).toBeNull()
  })
})
