<script setup lang="ts">
import { useRegisterSW } from 'virtual:pwa-register/vue'

/**
 * Pemberitahuan Service Worker (FR-QRN-05, PWA).
 *
 * registerType 'prompt': aplikasi tidak memuat ulang paksa saat ada versi
 * baru; pengguna memilih "Perbarui" agar pembaruan app shell diterapkan.
 */
const { needRefresh, offlineReady, updateServiceWorker } = useRegisterSW()

async function update(): Promise<void> {
  await updateServiceWorker(true)
}
</script>

<template>
  <div v-if="needRefresh || offlineReady" class="pwa" role="status">
    <template v-if="needRefresh">
      <span>Versi baru aplikasi tersedia.</span>
      <button class="btn pwa__btn" type="button" @click="update">Perbarui</button>
      <button class="chip" type="button" @click="needRefresh = false">Tutup</button>
    </template>
    <template v-else>
      <span>Aplikasi siap digunakan offline.</span>
      <button class="chip" type="button" @click="offlineReady = false">Tutup</button>
    </template>
  </div>
</template>

<style scoped>
.pwa {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 0.75rem;
  padding: 0.625rem 1.5rem;
  background: var(--surface-secondary-button);
  color: var(--text-primary);
  font-size: 0.9375rem;
}

.pwa__btn {
  min-height: var(--touch-target);
  padding: 0 0.875rem;
}
</style>
