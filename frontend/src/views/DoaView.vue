<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { useContentStore } from '@/stores/content'
import type { DhikrItem } from '@/types/ibadah'

/**
 * P13 Do'a harian (FR-QRN-03, FR-QRN-05, FR-QRN-08).
 *
 * - Pencarian judul/terjemah, chip kategori (Semua/Pagi/Malam/Perjalanan/…).
 * - Kartu doa: Arab, terjemah, sumber.
 * - Konten dari dataset offline (IndexedDB) sehingga tetap tampil saat offline.
 */
const content = useContentStore()

const items = ref<DhikrItem[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const query = ref('')
const category = ref('semua')

const CATEGORY_LABELS: Record<string, string> = {
  semua: 'Semua',
  pagi: 'Pagi',
  malam: 'Malam',
  perjalanan: 'Perjalanan',
}

const categories = computed(() => {
  const found = new Set<string>()
  for (const item of items.value) {
    if (item.variant) found.add(item.variant.toLowerCase())
  }
  const order = ['pagi', 'malam', 'perjalanan']
  const list = order.filter((key) => found.has(key))
  for (const key of found) if (!list.includes(key)) list.push(key)
  return ['semua', ...list]
})

const filtered = computed(() => {
  const needle = query.value.trim().toLowerCase()
  return items.value.filter((item) => {
    if (category.value !== 'semua' && (item.variant ?? '').toLowerCase() !== category.value) {
      return false
    }
    if (!needle) return true
    return (
      (item.title ?? '').toLowerCase().includes(needle) ||
      (item.translation ?? '').toLowerCase().includes(needle) ||
      (item.arabic ?? '').includes(needle)
    )
  })
})

const offline = computed(
  () => content.isOffline || (typeof navigator !== 'undefined' && navigator.onLine === false),
)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    items.value = await content.listDhikr('doa')
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Tidak dapat memuat doa.'
  } finally {
    loading.value = false
  }
}

function categoryLabel(key: string): string {
  return CATEGORY_LABELS[key] ?? key.charAt(0).toUpperCase() + key.slice(1)
}

onMounted(async () => {
  void content.refresh()
  await load()
})
</script>

<template>
  <section class="page doa">
    <div class="row row--between">
      <RouterLink class="back-pill" :to="{ name: 'dzikir' }">‹ Dzikir</RouterLink>
      <RouterLink class="chip chip--soft" :to="{ name: 'matsurat' }">Al-Ma'tsurat</RouterLink>
    </div>

    <div>
      <h1>Do'a harian</h1>
      <p class="page-head__sub">Doa pilihan dari Al-Qur'an dan sunnah</p>
    </div>

    <label class="visually-hidden" for="doa-search">Cari do'a</label>
    <input
      id="doa-search"
      v-model="query"
      class="field"
      type="search"
      placeholder="Cari do'a"
      autocomplete="off"
    />

    <div class="row" role="group" aria-label="Kategori doa">
      <button
        v-for="key in categories"
        :key="key"
        type="button"
        class="chip"
        :class="category === key ? '' : 'chip--soft'"
        :aria-pressed="category === key"
        @click="category = key"
      >
        {{ categoryLabel(key) }}
      </button>
    </div>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="3" title="Memuat doa" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <StateBlock
      v-else-if="filtered.length === 0"
      state="empty"
      message="Tidak ada doa yang cocok dengan pencarian."
    />

    <template v-else>
      <article v-for="item in filtered" :key="item.id" class="card stack--tight doa__card">
        <div class="row row--between">
          <p class="card__title">{{ item.title }}</p>
          <span v-if="item.variant" class="chip chip--soft">{{ categoryLabel(item.variant) }}</span>
        </div>
        <p class="arabic doa__arabic">{{ item.arabic }}</p>
        <p class="doa__translation">{{ item.translation }}</p>
        <p v-if="item.source" class="tiny">Sumber: {{ item.source }}</p>
      </article>

      <p v-if="offline" class="notice notice--warning">Mode tersimpan: doa dari salinan offline.</p>
    </template>
  </section>
</template>

<style scoped>
.doa__arabic {
  font-size: 24px;
  margin: 0;
}

.doa__translation {
  font-size: var(--font-size-body);
  color: var(--text-body);
  /* Sumber berupa URL panjang tanpa spasi; tanpa ini halaman menggulir
     horizontal di layar 320 px (WCAG 1.4.10). */
  overflow-wrap: anywhere;
}
</style>
