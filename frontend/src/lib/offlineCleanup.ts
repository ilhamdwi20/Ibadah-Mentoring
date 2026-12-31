/**
 * Pembersihan data lokal saat logout (SEC-10).
 *
 * Menghapus basis data offline IndexedDB, Cache Storage milik aplikasi,
 * dan kunci localStorage milik aplikasi (`ihm.*`). Cache precache Service
 * Worker (app shell statis) dipertahankan agar PWA tetap dapat dibuka
 * offline; respons privat tidak pernah masuk Cache Storage karena semua
 * `/api/` memakai NetworkOnly (SEC-10). Tidak memanggil API apa pun sehingga
 * tetap berjalan walau sesi sudah kedaluwarsa atau perangkat offline.
 */

import { deleteOfflineDb } from '@/lib/idb'

export const APP_STORAGE_PREFIX = 'ihm.'

export async function cleanupLocalData(): Promise<void> {
  if (typeof indexedDB !== 'undefined') {
    try {
      await deleteOfflineDb()
    } catch {
      // Pembersihan tetap lanjut ke Cache Storage dan localStorage.
    }
  }

  if (typeof caches !== 'undefined') {
    try {
      const names = await caches.keys()
      // vite-plugin-pwa owns the Workbox precache/runtime caches for the
      // static app shell. Deleting them would break offline navigation until
      // the Service Worker updates, so only app-owned caches are removed.
      const owned = names.filter((name) => !name.startsWith('workbox-'))
      await Promise.all(owned.map((name) => caches.delete(name)))
    } catch {
      // Cache Storage bisa tidak tersedia di konteks non-secure.
    }
  }

  if (typeof localStorage !== 'undefined') {
    try {
      const keys: string[] = []

      for (let i = 0; i < localStorage.length; i++) {
        const key = localStorage.key(i)

        if (key !== null && key.startsWith(APP_STORAGE_PREFIX)) {
          keys.push(key)
        }
      }

      for (const key of keys) {
        localStorage.removeItem(key)
      }
    } catch {
      // localStorage dapat diblokir oleh peramban; abaikan.
    }
  }
}
