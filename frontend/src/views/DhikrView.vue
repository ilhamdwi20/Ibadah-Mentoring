<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import IbadahSettings from '@/components/IbadahSettings.vue'
import { normalizePages, type MatsuratSession } from '@/lib/yaumiyah'
import { useAuthStore } from '@/stores/auth'
import { useContentStore } from '@/stores/content'
import { usePrefsStore } from '@/stores/prefs'
import { useYaumiyahShortcutStore } from '@/stores/yaumiyahShortcut'
import type { DhikrItem, DhikrType } from '@/types/ibadah'

/**
 * Doa, Al-Ma'tsurat, dan tasbih digital (FR-QRN-03, 04, 05, 07, 08).
 *
 * Seluruh konten tersedia dari salinan IndexedDB saat offline. Tasbih
 * menyimpan hitungan di perangkat (bertahan saat pindah layar). Pintasan
 * "Catat ke Yaumiyah" hanya tampil untuk peserta dan disembunyikan pada
 * tanggal halangan (BR-04).
 */
const route = useRoute()
const auth = useAuthStore()
const content = useContentStore()
const prefs = usePrefsStore()
const shortcut = useYaumiyahShortcutStore()

type TabKey = DhikrType

function initialTab(): TabKey {
  const query = route.query.tab

  return query === 'matsurat' || query === 'tasbih' ? query : 'doa'
}

const tab = ref<TabKey>(initialTab())
const variant = ref<'sughro' | 'kubro'>('sughro')
const session = ref<MatsuratSession>('pagi')

const doaItems = ref<DhikrItem[]>([])
const matsuratItems = ref<DhikrItem[]>([])
const tasbihItems = ref<DhikrItem[]>([])

const loading = ref(true)
const error = ref<string | null>(null)

const tilawahOpen = ref(false)
const tilawahPages = ref<number | string>(1)
const tilawahPagesError = computed(() =>
  normalizePages(tilawahPages.value) === null
    ? 'Jumlah halaman harus bilangan bulat 1–999.'
    : null,
)
const tilawahPageCount = computed(() => normalizePages(tilawahPages.value) ?? 1)

const offline = computed(
  () =>
    content.isOffline ||
    (typeof navigator !== 'undefined' && navigator.onLine === false),
)

const filteredMatsurat = computed(() =>
  matsuratItems.value
    .filter((item) => item.variant === variant.value && item.session === session.value)
    .sort((a, b) => a.order - b.order || a.id - b.id),
)

const currentItems = computed<DhikrItem[]>(() => {
  if (tab.value === 'doa') return doaItems.value
  if (tab.value === 'matsurat') return filteredMatsurat.value

  return tasbihItems.value
})

const emptyMessage = computed(() => {
  if (tab.value === 'doa') return 'Belum ada data doa di server.'
  if (tab.value === 'matsurat') {
    return `Belum ada data Al-Ma'tsurat ${variant.value === 'sughro' ? 'Sughro' : 'Kubro'} sesi ${
      session.value === 'pagi' ? 'pagi' : 'petang'
    }.`
  }

  return 'Belum ada data tasbih di server.'
})

const canShortcut = computed(() => tab.value === 'matsurat' && shortcut.canShow(session.value))

const sessionLabel = computed(() => (session.value === 'pagi' ? 'pagi' : 'petang'))

async function load(): Promise<void> {
  loading.value = true
  error.value = null

  try {
    const [doa, matsurat, tasbih] = await Promise.all([
      content.listDhikr('doa'),
      content.listDhikr('matsurat'),
      content.listDhikr('tasbih'),
    ])

    doaItems.value = doa
    matsuratItems.value = matsurat
    tasbihItems.value = tasbih
  } catch (caught) {
    error.value =
      caught instanceof Error ? caught.message : 'Tidak dapat memuat data dzikir.'
  } finally {
    loading.value = false
  }
}

function retry(): void {
  void content.refresh()
  void load()
}

onMounted(async () => {
  void content.refresh()
  await load()

  // Tab matsurat bisa langsung aktif saat mount (tautan ?tab=matsurat atau
  // navigasi SPA setelah login); watcher tab tidak berjalan untuk nilai awal.
  if (tab.value === 'matsurat' && auth.isAuthenticated && !shortcut.loaded) {
    void shortcut.load(session.value)
  }
})

watch(
  [tab, session],
  ([nextTab, nextSession], [prevTab, prevSession]) => {
    tilawahOpen.value = false
    tilawahPages.value = 1

    if (nextTab !== 'matsurat') {
      shortcut.reset()
      return
    }

    if (prevTab !== 'matsurat' || nextSession !== prevSession || !shortcut.loaded) {
      void shortcut.load(nextSession)
    }
  },
)

watch(
  () => auth.isAuthenticated,
  (isAuthenticated) => {
    if (tab.value !== 'matsurat') return

    if (isAuthenticated) {
      void shortcut.load(session.value)
    } else {
      shortcut.reset()
    }
  },
)

onBeforeUnmount(() => {
  shortcut.reset()
})

async function onRecordMatsurat(): Promise<void> {
  const result = await shortcut.recordMatsurat(session.value)

  if (result.ok && !result.already) {
    tilawahOpen.value = true
    tilawahPages.value = 1
  }
}

async function onRecordTilawah(): Promise<void> {
  if (tilawahPagesError.value) return

  const result = await shortcut.recordTilawah(tilawahPages.value, session.value)

  if (result.ok) {
    tilawahOpen.value = false
  }
}

function openTilawah(): void {
  if (tilawahPagesError.value) tilawahPages.value = 1
  tilawahOpen.value = true
}

function decrementPages(): void {
  tilawahPages.value = Math.max(1, tilawahPageCount.value - 1)
}

function incrementPages(): void {
  tilawahPages.value = Math.min(999, tilawahPageCount.value + 1)
}
</script>

<template>
  <section class="dhikr stack">
    <div class="card stack">
      <div>
        <h1>Doa, Al-Ma'tsurat &amp; Tasbih</h1>
        <p class="muted">
          Tersedia offline setelah tersimpan. Setiap butir mencantumkan sumber dan
          verifikatornya.
        </p>
      </div>

      <div class="row" role="tablist" aria-label="Jenis dzikir">
        <button
          class="chip"
          type="button"
          role="tab"
          data-testid="tab-doa"
          :aria-selected="tab === 'doa'"
          :aria-pressed="tab === 'doa'"
          @click="tab = 'doa'"
        >
          Doa
        </button>
        <button
          class="chip"
          type="button"
          role="tab"
          data-testid="tab-matsurat"
          :aria-selected="tab === 'matsurat'"
          :aria-pressed="tab === 'matsurat'"
          @click="tab = 'matsurat'"
        >
          Al-Ma'tsurat
        </button>
        <button
          class="chip"
          type="button"
          role="tab"
          data-testid="tab-tasbih"
          :aria-selected="tab === 'tasbih'"
          :aria-pressed="tab === 'tasbih'"
          @click="tab = 'tasbih'"
        >
          Tasbih
        </button>
      </div>

      <p v-if="offline" class="notice" role="status">
        Mode offline: menampilkan data yang tersimpan di perangkat.
      </p>
      <p v-if="content.syncing" class="muted" role="status">Memeriksa pembaruan data offline…</p>
      <p v-else-if="content.dhikrVersion" class="muted">
        Data dzikir offline versi {{ content.dhikrVersion }}.
      </p>
      <p v-if="content.error" class="notice" role="status">
        {{ content.error }}
        <button class="chip" type="button" @click="content.refresh()">Coba lagi</button>
      </p>
    </div>

    <div v-if="tab === 'matsurat'" class="card stack" aria-label="Pilihan Al-Ma'tsurat">
      <div class="row" role="group" aria-label="Jenis Al-Ma'tsurat">
        <button
          class="chip"
          type="button"
          data-testid="variant-sughro"
          :aria-pressed="variant === 'sughro'"
          @click="variant = 'sughro'"
        >
          Sughro
        </button>
        <button
          class="chip"
          type="button"
          data-testid="variant-kubro"
          :aria-pressed="variant === 'kubro'"
          @click="variant = 'kubro'"
        >
          Kubro
        </button>
      </div>
      <div class="row" role="group" aria-label="Waktu Al-Ma'tsurat">
        <button
          class="chip"
          type="button"
          data-testid="session-pagi"
          :aria-pressed="session === 'pagi'"
          @click="session = 'pagi'"
        >
          Pagi
        </button>
        <button
          class="chip"
          type="button"
          data-testid="session-petang"
          :aria-pressed="session === 'petang'"
          @click="session = 'petang'"
        >
          Petang
        </button>
      </div>
    </div>

    <section class="stack" aria-label="Daftar dzikir">
      <p v-if="loading" class="notice" role="status">Memuat data dzikir…</p>

      <div v-else-if="error && currentItems.length === 0" class="card stack">
        <p class="notice notice--error" role="alert">{{ error }}</p>
        <div class="row">
          <button class="btn" type="button" @click="retry">Coba lagi</button>
        </div>
      </div>

      <p v-else-if="currentItems.length === 0" class="card muted">{{ emptyMessage }}</p>

      <template v-else>
        <p v-if="error" class="notice notice--error" role="alert">{{ error }}</p>

        <article
          v-for="item in currentItems"
          :key="item.id"
          class="card stack dhikr__item"
          :data-dhikr-id="item.id"
        >
          <h2 class="dhikr__title">
            <span v-if="tab === 'matsurat'" class="muted dhikr__order">{{ item.order }}.</span>
            {{ item.title ?? (tab === 'tasbih' ? 'Tasbih' : 'Dzikir') }}
          </h2>

          <p v-if="item.arabic" class="arabic" lang="ar" dir="rtl">{{ item.arabic }}</p>
          <p v-if="item.translation" class="dhikr__translation">{{ item.translation }}</p>

          <div v-if="tab === 'tasbih'" class="tasbih row">
            <p class="tasbih__count" data-testid="tasbih-count">{{ prefs.tasbihCount(item.id) }}</p>
            <button class="btn" type="button" @click="prefs.incrementTasbih(item.id)">
              Hitung
            </button>
            <button
              class="chip"
              type="button"
              :disabled="prefs.tasbihCount(item.id) === 0"
              @click="prefs.resetTasbih(item.id)"
            >
              Reset
            </button>
          </div>

          <p class="muted dhikr__source">
            Sumber: {{ item.source ?? 'belum dicantumkan' }}
            <template v-if="item.verified_by"> · Disetujui: {{ item.verified_by }}</template>
          </p>
        </article>
      </template>
    </section>

    <template v-if="tab === 'matsurat'">
      <section
        v-if="canShortcut"
        class="card stack shortcut"
        aria-label="Catat ke Yaumiyah"
        data-testid="yaumiyah-shortcut"
      >
        <h2>Catat ke Yaumiyah</h2>
        <p class="muted">
          Tandai Al-Ma'tsurat {{ sessionLabel }} hari ini
          <template v-if="shortcut.today">({{ shortcut.today }})</template>.
          Tawaran mencatat tilawah tidak dikirim otomatis; Anda yang memilih.
        </p>

        <div class="row">
          <button
            v-if="!shortcut.alreadyRecorded(session)"
            class="btn"
            type="button"
            data-testid="record-matsurat"
            :disabled="shortcut.submittingMatsurat"
            @click="onRecordMatsurat"
          >
            {{ shortcut.submittingMatsurat ? 'Menyimpan…' : `Tandai Al-Ma'tsurat ${sessionLabel}` }}
          </button>
          <span v-else class="notice" data-testid="matsurat-recorded">
            Al-Ma'tsurat {{ sessionLabel }} sudah tercatat di Yaumiyah hari ini.
          </span>

          <button
            v-if="!tilawahOpen"
            class="chip"
            type="button"
            data-testid="open-tilawah"
            @click="openTilawah"
          >
            Catat halaman tilawah
          </button>
        </div>

        <div v-if="tilawahOpen" class="stack shortcut__tilawah" data-testid="tilawah-prompt">
          <p>
            Apakah Anda membaca tilawah bersama Al-Ma'tsurat ini? Jumlah halaman tidak
            pernah negatif.
          </p>
          <div class="row">
            <button
              class="chip"
              type="button"
              aria-label="Kurangi halaman"
              data-testid="tilawah-dec"
              :disabled="tilawahPageCount <= 1"
              @click="decrementPages"
            >
              −
            </button>
            <input
              v-model.number="tilawahPages"
              class="field shortcut__pages"
              type="number"
              min="1"
              max="999"
              step="1"
              inputmode="numeric"
              aria-label="Jumlah halaman tilawah"
              :aria-invalid="tilawahPagesError ? 'true' : undefined"
              data-testid="tilawah-pages"
            />
            <button
              class="chip"
              type="button"
              aria-label="Tambah halaman"
              data-testid="tilawah-inc"
              @click="incrementPages"
            >
              +
            </button>
          </div>
          <p
            v-if="tilawahPagesError"
            class="notice notice--error"
            role="alert"
            data-testid="tilawah-error"
          >
            {{ tilawahPagesError }}
          </p>
          <div class="row">
            <button
              class="btn"
              type="button"
              data-testid="record-tilawah"
              :disabled="shortcut.submittingTilawah || Boolean(tilawahPagesError)"
              @click="onRecordTilawah"
            >
              {{ shortcut.submittingTilawah ? 'Menyimpan…' : 'Catat tilawah' }}
            </button>
            <button class="btn btn--secondary" type="button" @click="tilawahOpen = false">
              Tidak sekarang
            </button>
          </div>
        </div>

        <p v-if="shortcut.message" class="notice" role="status" data-testid="shortcut-message">
          {{ shortcut.message }}
        </p>
        <p
          v-if="shortcut.error"
          class="notice notice--error"
          role="alert"
          data-testid="shortcut-error"
        >
          {{ shortcut.error }}
        </p>
      </section>

      <section
        v-else-if="!auth.isAuthenticated"
        class="card stack"
        aria-label="Catat ke Yaumiyah"
        data-testid="shortcut-guest"
      >
        <h2>Catat ke Yaumiyah</h2>
        <p class="muted">
          Masuk sebagai peserta untuk mencatat Al-Ma'tsurat pagi/petang ke Yaumiyah.
          Tamu tetap dapat membaca Al-Ma'tsurat secara offline.
        </p>
        <div class="row">
          <RouterLink
            class="btn btn--secondary"
            :to="{ name: 'login', query: { next: route.fullPath } }"
          >
            Masuk
          </RouterLink>
        </div>
      </section>

      <p v-else-if="shortcut.loading" class="muted">Memeriksa status Yaumiyah…</p>
      <p v-else-if="shortcut.loadError" class="notice" role="status">
        {{ shortcut.loadError }}
      </p>
    </template>

    <IbadahSettings />
  </section>
</template>

<style scoped>
.dhikr__item + .dhikr__item {
  margin-top: 0;
}

.dhikr__title {
  margin: 0;
  font-size: 1.125rem;
}

.dhikr__order {
  font-weight: 500;
}

.dhikr__translation {
  margin: 0;
}

.dhikr__source {
  font-size: 0.8125rem;
}

.tasbih__count {
  margin: 0;
  min-width: 3.5rem;
  font-size: 2rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}

.shortcut {
  border-left: 4px solid var(--accent-primary);
}

.shortcut__pages {
  width: 5.5rem;
  text-align: center;
}
</style>
