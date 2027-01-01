<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { useAuthStore } from '@/stores/auth'
import { useContentStore } from '@/stores/content'
import { usePrefsStore } from '@/stores/prefs'
import { useYaumiyahShortcutStore } from '@/stores/yaumiyahShortcut'
import type { DhikrItem } from '@/types/ibadah'

/**
 * P12 Bacaan Al-Ma'tsurat (FR-QRN-03, FR-QRN-07, FR-QRN-08).
 *
 * - Sughro/Kubro + pagi/petang.
 * - Kartu "Bacaan aktif" dengan hitungan 0 / n dan bacaan berikutnya.
 * - Tombol "Selesai, catat ke Yaumiyah" hanya untuk peserta dan hilang saat
 *   tanggal halangan (BR-04) - mengikuti status pintasan yaumiyah.
 * - Semua bacaan tersedia offline dari IndexedDB.
 */
const route = useRoute()
const auth = useAuthStore()
const content = useContentStore()
const prefs = usePrefsStore()
const shortcut = useYaumiyahShortcutStore()

type Variant = 'sughro' | 'kubro'
type Session = 'pagi' | 'petang'

const variant = ref<Variant>(route.query.variant === 'kubro' ? 'kubro' : 'sughro')
const session = ref<Session>(route.query.session === 'petang' ? 'petang' : 'pagi')

const items = ref<DhikrItem[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const index = ref(0)

const total = computed(() => items.value.length)
const active = computed<DhikrItem | null>(() => items.value[index.value] ?? null)
const next = computed<DhikrItem | null>(() => items.value[index.value + 1] ?? null)
const progressPercent = computed(() =>
  total.value === 0 ? 0 : Math.round(((index.value + 1) / total.value) * 100),
)

const sessionLabel = computed(() => (session.value === 'pagi' ? 'Dzikir pagi' : 'Dzikir petang'))

const offline = computed(
  () => content.isOffline || (typeof navigator !== 'undefined' && navigator.onLine === false),
)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const list = await content.listDhikr('matsurat')
    items.value = list
      .filter((item) => item.variant === variant.value && item.session === session.value)
      .sort((a, b) => a.order - b.order || a.id - b.id)
    index.value = 0
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Tidak dapat memuat bacaan.'
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  void content.refresh()
  await load()
  if (auth.isAuthenticated && !shortcut.loaded) {
    void shortcut.load(session.value)
  }
})

watch([variant, session], async () => {
  await load()
  if (auth.isAuthenticated) {
    void shortcut.load(session.value)
  }
})

function nextCard(): void {
  if (index.value < total.value - 1) index.value += 1
}

function prevCard(): void {
  if (index.value > 0) index.value -= 1
}

function restart(): void {
  index.value = 0
}

function shrinkArabic(): void {
  prefs.setArabicFontSize(prefs.arabicFontSize - 2)
}

function growArabic(): void {
  prefs.setArabicFontSize(prefs.arabicFontSize + 2)
}

async function recordMatsurat(): Promise<void> {
  await shortcut.recordMatsurat(session.value)
}

function countLabel(item: DhikrItem | null): string {
  if (!item) return ''
  const count = (item as unknown as { repeat?: number }).repeat
  if (typeof count === 'number' && count > 0) return `Dibaca ${count} kali`
  return ''
}
</script>

<template>
  <section class="page matsurat">
    <div class="row row--between">
      <RouterLink class="back-pill" :to="{ name: 'dzikir' }">‹ Dzikir</RouterLink>
      <RouterLink class="chip chip--soft" :to="{ name: 'doa' }">Doa harian</RouterLink>
    </div>

    <div>
      <h1>Al-Ma'tsurat</h1>
      <p class="page-head__sub">Sughro &amp; Kubro · pagi dan petang · tersedia offline.</p>
    </div>

    <div class="segmented" role="group" aria-label="Pilih versi">
      <button
        type="button"
        class="segmented__item"
        :aria-pressed="variant === 'sughro'"
        @click="variant = 'sughro'"
      >
        Sughro
      </button>
      <button
        type="button"
        class="segmented__item"
        :aria-pressed="variant === 'kubro'"
        @click="variant = 'kubro'"
      >
        Kubro
      </button>
    </div>

    <div class="segmented" role="group" aria-label="Pilih waktu">
      <button
        type="button"
        class="segmented__item"
        :aria-pressed="session === 'pagi'"
        @click="session = 'pagi'"
      >
        Pagi
      </button>
      <button
        type="button"
        class="segmented__item"
        :aria-pressed="session === 'petang'"
        @click="session = 'petang'"
      >
        Petang
      </button>
    </div>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="3" title="Memuat bacaan" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <StateBlock
      v-else-if="total === 0"
      state="empty"
      message="Belum ada bacaan Al-Ma'tsurat untuk pilihan ini."
    />

    <template v-else>
      <div class="progress" role="progressbar" :aria-valuenow="progressPercent" aria-valuemin="0" aria-valuemax="100">
        <div class="progress__value" :style="{ width: `${progressPercent}%` }" />
      </div>

      <div v-if="active" class="card card--soft matsurat__active">
        <div class="row row--between">
          <span class="chip chip--soft">{{ sessionLabel }}</span>
          <span class="tiny">{{ index + 1 }} / {{ total }}</span>
        </div>
        <p class="arabic matsurat__arabic">{{ active.arabic }}</p>
        <p class="tiny">{{ active.translation }}</p>
        <div class="row row--between">
          <span v-if="countLabel(active)" class="chip matsurat__count">{{ index + 1 }} · {{ countLabel(active) }}</span>
          <span v-if="active.source" class="tiny">Sumber: {{ active.source }}</span>
        </div>
        <div class="row">
          <button type="button" class="btn btn--secondary btn--sm" :disabled="index === 0" @click="prevCard">
            ‹ Sebelumnya
          </button>
          <button type="button" class="btn btn--sm" :disabled="index >= total - 1" @click="nextCard">
            Berikutnya ›
          </button>
          <button type="button" class="btn btn--ghost btn--sm" @click="restart">Ulangi</button>
        </div>
      </div>

      <div v-if="next" class="card">
        <p class="card__label">Berikutnya · {{ index + 2 }} dari {{ total }}</p>
        <p class="arabic matsurat__arabic-next">{{ next.arabic }}</p>
        <p class="tiny">{{ next.translation }}</p>
        <p v-if="next.source" class="tiny">Sumber: {{ next.source }}</p>
      </div>

      <div class="row row--between matsurat__font">
        <p class="tiny">Ukuran huruf Arab · tersedia offline.</p>
        <div class="row row--nowrap matsurat__font-btns">
          <button type="button" class="btn-round" aria-label="Perkecil huruf Arab" @click="shrinkArabic">
            A−
          </button>
          <button type="button" class="btn-round" aria-label="Perbesar huruf Arab" @click="growArabic">
            A+
          </button>
        </div>
      </div>

      <button
        v-if="shortcut.canShow(session)"
        type="button"
        class="btn btn--block"
        :disabled="shortcut.submittingMatsurat"
        @click="recordMatsurat"
      >
        {{ shortcut.alreadyRecorded(session) ? "Sudah tercatat di Yaumiyah" : 'Selesai, catat ke Yaumiyah' }}
      </button>
      <p v-if="shortcut.canShow(session)" class="tiny">Catatan: tidak muncul pada tanggal halangan.</p>

      <p v-if="shortcut.message" class="notice" role="status">{{ shortcut.message }}</p>
      <p v-if="shortcut.error" class="notice notice--error" role="alert">{{ shortcut.error }}</p>

      <p v-if="offline" class="notice notice--warning">Mode tersimpan: bacaan dari salinan offline.</p>
    </template>
  </section>
</template>

<style scoped>
.matsurat__active {
  padding: 1rem;
  border-radius: var(--radius-card-lg);
}

.matsurat__arabic {
  font-size: 21px;
  margin: 0.5rem 0;
}

.matsurat__arabic-next {
  font-size: 16px;
  margin: 0.25rem 0;
}

.matsurat__count {
  color: var(--accent-primary);
  border-color: var(--accent-soft-strong);
}

.matsurat__font {
  gap: 0.5rem;
}

.matsurat__font-btns {
  gap: 0.5rem;
}
</style>
