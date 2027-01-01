<script setup lang="ts">
import { onMounted } from 'vue'
import { usePrayerStore } from '@/stores/prayer'

/**
 * Tanggal Hijriah yang tampil di semua layar (FR-PRY-05).
 *
 * Sumber utama server (`GET /calendar/hijri`) sehingga perubahan
 * `hijri_offset` oleh super admin berlaku di mana pun; saat offline dipakai
 * offset terakhir yang tersimpan di perangkat.
 */
const prayer = usePrayerStore()

onMounted(() => {
  if (prayer.hijriPayload === null) {
    void prayer.loadCalendar()
  }
})
</script>

<template>
  <span
    class="hijri"
    data-testid="hijri-date"
    :title="prayer.hijriPayload ? `Sumber: ${prayer.hijriPayload.source}` : 'Tanggal Hijriah'"
  >
    {{ prayer.hijri.formatted }}
  </span>
</template>

<style scoped>
.hijri {
  font-size: 0.8125rem;
  color: var(--text-secondary);
  white-space: nowrap;
}
</style>
