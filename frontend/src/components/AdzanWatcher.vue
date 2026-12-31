<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue'
import { useContentStore } from '@/stores/content'
import { usePrayerStore } from '@/stores/prayer'

/**
 * Pengamat waktu untuk countdown, adzan (FR-PRY-04), dan status online.
 *
 * Jam berjalan selama aplikasi terbuka; suara adzan diputar satu kali pada
 * jendela satu menit setelah waktu sholat bila pengguna sudah mengaktifkan
 * suara adzan. Komponen ini tidak menampilkan apa pun.
 */
const prayer = usePrayerStore()
const content = useContentStore()

function handleOnline(): void {
  content.setOnline(true)
  void prayer.loadSchedule()
  void prayer.loadCalendar()

  if (content.loaded) {
    void content.refresh()
  }
}

function handleOffline(): void {
  content.setOnline(false)
}

onMounted(() => {
  prayer.startClock()

  if (typeof window !== 'undefined') {
    window.addEventListener('online', handleOnline)
    window.addEventListener('offline', handleOffline)
  }
})

onBeforeUnmount(() => {
  prayer.stopClock()

  if (typeof window !== 'undefined') {
    window.removeEventListener('online', handleOnline)
    window.removeEventListener('offline', handleOffline)
  }
})
</script>

<template>
  <span class="visually-hidden" aria-hidden="true" />
</template>
