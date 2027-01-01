/**
 * Basis data offline IndexedDB (FR-QRN-05, SEC-10).
 *
 * Store `datasets` menyimpan satu rekaman utuh per dataset (quran, dhikr) beserta
 * `content_version` dan checksum. Penggantian versi menimpa rekaman lama dalam
 * satu transaksi sehingga tidak ada campuran data antarversi.
 * Store `prayer` menyimpan cache jadwal sholat per kota dan bulan.
 */

export const OFFLINE_DB_NAME = 'ihm_offline'
export const OFFLINE_DB_VERSION = 1

export interface StoredDataset<T> {
  name: string
  version: string
  checksum: string | null
  data: T
  saved_at: string
}

export interface StoredPrayerSchedule {
  key: string
  city_code: string
  month: string
  payload: unknown
  meta: unknown
  saved_at: string
}

let dbPromise: Promise<IDBDatabase> | null = null

function factory(): IDBFactory {
  if (typeof indexedDB === 'undefined') {
    throw new Error('IndexedDB tidak tersedia di perangkat ini.')
  }

  return indexedDB
}

export function openOfflineDb(): Promise<IDBDatabase> {
  if (dbPromise) return dbPromise

  dbPromise = new Promise<IDBDatabase>((resolve, reject) => {
    const request = factory().open(OFFLINE_DB_NAME, OFFLINE_DB_VERSION)

    request.onupgradeneeded = () => {
      const db = request.result

      if (!db.objectStoreNames.contains('datasets')) {
        db.createObjectStore('datasets', { keyPath: 'name' })
      }

      if (!db.objectStoreNames.contains('prayer')) {
        db.createObjectStore('prayer', { keyPath: 'key' })
      }
    }

    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error ?? new Error('Gagal membuka penyimpanan offline.'))
    request.onblocked = () => reject(new Error('Penyimpanan offline sedang dipakai tab lain.'))
  }).catch((caught: unknown) => {
    dbPromise = null
    throw caught
  })

  return dbPromise
}

function runRequest<T>(
  storeName: 'datasets' | 'prayer',
  mode: IDBTransactionMode,
  run: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
  return openOfflineDb().then(
    (db) =>
      new Promise<T>((resolve, reject) => {
        const tx = db.transaction(storeName, mode)
        const request = run(tx.objectStore(storeName))

        request.onsuccess = () => resolve(request.result)
        request.onerror = () => reject(request.error ?? new Error('Operasi penyimpanan offline gagal.'))
        tx.onabort = () => reject(tx.error ?? new Error('Transaksi penyimpanan offline dibatalkan.'))
      }),
  )
}

function runWrite(
  storeName: 'datasets' | 'prayer',
  run: (store: IDBObjectStore) => void,
): Promise<void> {
  return openOfflineDb().then(
    (db) =>
      new Promise<void>((resolve, reject) => {
        const tx = db.transaction(storeName, 'readwrite')

        try {
          run(tx.objectStore(storeName))
        } catch (caught) {
          reject(caught)
          return
        }

        tx.oncomplete = () => resolve()
        tx.onerror = () => reject(tx.error ?? new Error('Gagal menyimpan data offline.'))
        tx.onabort = () => reject(tx.error ?? new Error('Penyimpanan data offline dibatalkan.'))
      }),
  )
}

export async function getDataset<T>(name: string): Promise<StoredDataset<T> | null> {
  if (typeof indexedDB === 'undefined') return null

  try {
    const result = await runRequest<StoredDataset<T> | undefined>('datasets', 'readonly', (store) =>
      store.get(name),
    )

    return result ?? null
  } catch {
    return null
  }
}

/** Menimpa seluruh dataset dalam satu transaksi (penggantian utuh saat versi naik). */
export async function putDataset<T>(record: StoredDataset<T>): Promise<void> {
  await runWrite('datasets', (store) => {
    store.put(record)
  })
}

export async function getPrayerScheduleCache(key: string): Promise<StoredPrayerSchedule | null> {
  if (typeof indexedDB === 'undefined') return null

  try {
    const result = await runRequest<StoredPrayerSchedule | undefined>('prayer', 'readonly', (store) =>
      store.get(key),
    )

    return result ?? null
  } catch {
    return null
  }
}

export async function putPrayerScheduleCache(entry: StoredPrayerSchedule): Promise<void> {
  await runWrite('prayer', (store) => {
    store.put(entry)
  })
}

/** Menghapus salinan offline bacaan dan jadwal tanpa menyentuh data server. */
export async function clearOfflineCache(): Promise<void> {
  if (typeof indexedDB === 'undefined') return

  const db = await openOfflineDb()

  await new Promise<void>((resolve, reject) => {
    const tx = db.transaction(['datasets', 'prayer'], 'readwrite')
    tx.objectStore('datasets').clear()
    tx.objectStore('prayer').clear()
    tx.oncomplete = () => resolve()
    tx.onerror = () => reject(tx.error ?? new Error('Gagal menghapus cache offline.'))
    tx.onabort = () => reject(tx.error ?? new Error('Penghapusan cache offline dibatalkan.'))
  })
}

/** Menutup dan menghapus seluruh basis data offline (dipakai saat logout, SEC-10). */
export function deleteOfflineDb(): Promise<void> {
  if (typeof indexedDB === 'undefined') return Promise.resolve()

  return (dbPromise ?? Promise.resolve(null))
    .catch(() => null)
    .then(
      (db) =>
        new Promise<void>((resolve) => {
          if (db) db.close()
          dbPromise = null

          const request = factory().deleteDatabase(OFFLINE_DB_NAME)
          request.onsuccess = () => resolve()
          request.onerror = () => resolve()
          request.onblocked = () => resolve()
        }),
    )
}
