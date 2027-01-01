<script setup lang="ts">
import { computed } from 'vue'

/**
 * State / S1 - enam kondisi tampilan: memuat, kosong, gagal, offline,
 * berhasil, dan terkunci (sesuai wireframe "S1 States").
 *
 * Semua layar memakai komponen ini supaya perilaku dan teks tetap seragam.
 * `role="status"` untuk kondisi informatif, `role="alert"` untuk galat.
 */
const props = withDefaults(
  defineProps<{
    state: 'loading' | 'empty' | 'error' | 'offline' | 'success' | 'locked'
    title?: string
    message?: string
    /** Label tombol aksi utama; null = tanpa tombol. */
    actionLabel?: string | null
    /** Label chip kecil di bawah pesan (mis. "H+1 terlewat", "Mode tersimpan"). */
    hint?: string | null
    /** Baris skeleton (jumlah kotak abu-abu) saat state = loading. */
    skeletonRows?: number
    /**
     * Elemen judul. Layar yang belum punya <h1> (mis. halaman tidak
     * ditemukan) memakai "h1" agar struktur heading tetap satu per layar.
     */
    titleTag?: 'p' | 'h1' | 'h2'
  }>(),
  {
    title: '',
    message: '',
    actionLabel: null,
    hint: null,
    skeletonRows: 3,
    titleTag: 'p',
  },
)

const emit = defineEmits<{ (e: 'action'): void }>()

const defaults: Record<typeof props.state, { title: string; message: string }> = {
  loading: { title: 'Memuat', message: 'Sedang mengambil data…' },
  empty: { title: 'Kosong', message: 'Belum ada data tersimpan.' },
  error: { title: 'Gagal', message: 'Data belum dimuat. Isian Anda tetap tersimpan.' },
  offline: {
    title: 'Offline',
    message: 'Anda sedang offline. Menampilkan jadwal dan bacaan tersimpan.',
  },
  success: { title: 'Berhasil', message: 'Data tersimpan.' },
  locked: {
    title: 'Terkunci',
    message: 'Tanggal ini sudah lewat batas pengisian (H+1) dan tidak bisa diubah.',
  },
}

const resolvedTitle = computed(() => props.title || defaults[props.state].title)
const resolvedMessage = computed(() => props.message || defaults[props.state].message)

const defaultHint = computed(() => {
  if (props.state === 'locked') return 'H+1 terlewat'
  if (props.state === 'offline') return 'Mode tersimpan'
  if (props.state === 'loading') return null
  if (props.state === 'success') return 'Tersimpan'
  return null
})

// withDefaults mengisi prop opsional dengan default, jadi `hint: undefined`
// dari pemanggil menjadi `null` dan tidak bisa dibedakan dari "tanpa chip".
// Pakai string kosong sebagai penanda "sembunyikan chip"; nilai lain berarti
// chip bawaan sesuai state.
const resolvedHint = computed(() => {
  if (props.hint === '') return null

  return props.hint ?? defaultHint.value
})
const defaultAction = computed(() => {
  if (props.state === 'error') return 'Coba lagi'
  if (props.state === 'empty') return null
  return null
})
const showAction = computed(() => (props.actionLabel === null ? defaultAction.value : props.actionLabel))
</script>

<template>
  <div
    v-if="state === 'loading'"
    class="state state--loading"
    role="status"
    aria-live="polite"
    aria-busy="true"
  >
    <span class="state__spinner" aria-hidden="true" />
    <span class="visually-hidden">{{ resolvedTitle }}</span>
    <div class="state__skeleton" aria-hidden="true">
      <span v-for="n in skeletonRows" :key="n" class="state__skeleton-row" />
    </div>
  </div>

  <div
    v-else
    class="state"
    :class="`state--${state}`"
    :role="state === 'error' ? 'alert' : 'status'"
    data-testid="state"
    :data-state="state"
  >
    <div class="state__icon" aria-hidden="true">
      <template v-if="state === 'empty'">◫</template>
      <template v-else-if="state === 'error'">!</template>
      <template v-else-if="state === 'offline'">☁</template>
      <template v-else-if="state === 'success'">✓</template>
      <template v-else>🔒</template>
    </div>
    <component :is="titleTag" class="state__title">{{ resolvedTitle }}</component>
    <p class="state__message">{{ resolvedMessage }}</p>
    <span v-if="resolvedHint" class="state__hint">{{ resolvedHint }}</span>
    <button
      v-if="showAction && state !== 'success'"
      type="button"
      class="state__action"
      @click="emit('action')"
    >
      {{ showAction }}
    </button>
  </div>
</template>

<style scoped>
.state {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.375rem;
  padding: 1.5rem 1rem;
  text-align: center;
}

.state__icon {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 60px;
  height: 60px;
  border-radius: 50%;
  background: var(--accent-soft);
  color: var(--accent-primary);
  font-size: 24px;
  font-weight: 700;
  margin-bottom: 0.375rem;
}

.state--error .state__icon {
  background: var(--danger-soft);
  color: var(--danger-text);
}

.state--offline .state__icon {
  background: var(--warning-soft);
  color: var(--warning-text);
}

.state--success .state__icon {
  background: var(--accent-soft);
  color: var(--accent-primary);
}

.state--locked .state__icon {
  background: var(--neutral-chip-bg);
  color: var(--text-secondary);
  font-size: 20px;
}

.state__title {
  font-size: 15px;
  font-weight: 700;
  color: var(--text-primary);
}

.state__message {
  max-width: 26rem;
  font-size: var(--font-size-small);
  color: var(--text-secondary);
}

.state__hint {
  display: inline-flex;
  align-items: center;
  min-height: 26px;
  padding: 0 0.8125rem;
  border-radius: 13px;
  background: var(--neutral-chip-bg);
  color: var(--text-body);
  font-size: 10px;
  font-weight: 600;
}

.state--offline .state__hint {
  background: var(--warning-soft);
  color: var(--warning-text);
}

.state--success .state__hint {
  background: var(--accent-primary);
  color: var(--text-on-accent);
}

.state__action {
  margin-top: 0.5rem;
  min-height: 34px;
  padding: 0 0.9375rem;
  border: 0;
  border-radius: 16px;
  background: var(--accent-primary);
  color: var(--text-on-accent);
  font-size: var(--font-size-tiny);
  font-weight: 700;
}

.state--error .state__action {
  background: var(--danger-soft);
  color: var(--danger-text);
}

/* Memuat: skeleton + spinner. */
.state--loading {
  align-items: stretch;
  gap: 0.75rem;
}

.state__spinner {
  width: 22px;
  height: 22px;
  margin: 0 auto;
  border: 3px solid var(--accent-soft);
  border-top-color: var(--accent-mid);
  border-radius: 50%;
  animation: state-spin 0.9s linear infinite;
}

.state__skeleton {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
}

.state__skeleton-row {
  display: block;
  height: 18px;
  border-radius: 9px;
  background: var(--surface-secondary-button);
  animation: state-pulse 1.4s ease-in-out infinite;
}

.state__skeleton-row:first-child {
  height: 72px;
  border-radius: 18px;
}

@keyframes state-spin {
  to {
    transform: rotate(360deg);
  }
}

@keyframes state-pulse {
  0%,
  100% {
    opacity: 1;
  }
  50% {
    opacity: 0.55;
  }
}
</style>
