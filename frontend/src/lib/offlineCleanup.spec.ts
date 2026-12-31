import 'fake-indexeddb/auto'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { putDataset, getDataset, putPrayerScheduleCache } from './idb'
import { cleanupLocalData } from './offlineCleanup'

afterEach(async () => {
  vi.unstubAllGlobals()
  localStorage.clear()
})

describe('pembersihan data lokal saat logout (SEC-10)', () => {
  it('preserves the Workbox app-shell precache on logout while clearing private data', async () => {
    await putDataset({
      name: 'quran',
      version: '2026.1',
      checksum: 'c',
      data: { surahs: [] },
      saved_at: '2026-12-31T00:00:00.000Z',
    })
    await putPrayerScheduleCache({
      key: 'c-makassar:2026-12',
      city_code: 'c-makassar',
      month: '2026-12',
      payload: {},
      meta: {},
      saved_at: '2026-12-31T00:00:00.000Z',
    })

    localStorage.setItem('ihm.prefs', '{"darkMode":true}')
    localStorage.setItem('ihm.tasbih', '{"counts":{"1":5}}')
    localStorage.setItem('ihm.pending_last_read', '{"surah":2,"ayah":255}')
    localStorage.setItem('aplikasi-lain', 'tetap')

    const deleteCache = vi.fn(async () => true)
    const keys = vi.fn(async () => [
      'workbox-precache-v2-http://localhost/',
      'workbox-runtime-http://localhost/',
      'ihm-shell',
    ])
    vi.stubGlobal('caches', { keys, delete: deleteCache })

    await cleanupLocalData()

    expect(keys).toHaveBeenCalledTimes(1)
    expect(deleteCache).toHaveBeenCalledTimes(1)
    expect(deleteCache).toHaveBeenCalledWith('ihm-shell')
    expect(deleteCache).not.toHaveBeenCalledWith('workbox-precache-v2-http://localhost/')
    expect(deleteCache).not.toHaveBeenCalledWith('workbox-runtime-http://localhost/')

    expect(localStorage.getItem('ihm.prefs')).toBeNull()
    expect(localStorage.getItem('ihm.tasbih')).toBeNull()
    expect(localStorage.getItem('ihm.pending_last_read')).toBeNull()
    expect(localStorage.getItem('aplikasi-lain')).toBe('tetap')

    expect(await getDataset('quran')).toBeNull()
  })
})
