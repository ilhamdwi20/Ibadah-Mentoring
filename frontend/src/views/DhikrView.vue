<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import IbadahSettings from '@/components/IbadahSettings.vue'
import StateBlock from '@/components/StateBlock.vue'
import { normalizePages, type MatsuratSession } from '@/lib/yaumiyah'
import { useAuthStore } from '@/stores/auth'
import { useContentStore } from '@/stores/content'
import { usePrefsStore } from '@/stores/prefs'
import { useYaumiyahShortcutStore } from '@/stores/yaumiyahShortcut'
import type { DhikrItem, DhikrType } from '@/types/ibadah'

/**
 * P6 Dzikir dan tasbih (FR-QRN-03, 04, 05, 07, 08).
 *
 * - Kartu "Al-Ma'tsurat" dengan 4 tombol cepat (Sughro/Kubro × pagi/petang);
 *   tombol membuka bacaan di layar P12.
 * - Kartu "Do'a harian" menuju P13.
 * - Kartu tasbih hijau gelap: cincin besar 132px, hitungan 52/700,
 *   chip "Target 33", tombol Ganti dzikir & Reset.
 * - Seluruh konten tersedia dari salinan IndexedDB saat offline.
 * - Pintasan "Catat ke Yaumiyah" hanya tampil untuk peserta dan disembunyikan
 *   pada tanggal halangan (BR-04).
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

/** Tasbih pertama dipakai untuk kartu cincin (P6). */
const activeTasbih = computed<DhikrItem | null>(() => tasbihItems.value[0] ?? null)
const tasbihCount = computed(() =>
  activeTasbih.value ? prefs.tasbihCount(activeTasbih.value.id) : 0,
)
const TASBIH_TARGET = 33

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

function openTasbih(): void {
  tab.value = 'tasbih'
}

function openDoa(): void {
  tab.value = 'doa'
}

function tapTasbih(): void {
  if (activeTasbih.value) prefs.incrementTasbih(activeTasbih.value.id)
}

function resetTasbih(): void {
  if (activeTasbih.value) prefs.resetTasbih(activeTasbih.value.id)
}
</script>

<template>
  <section class="page dhikr">
    <div class="page-head">
      <div>
        <h1>Dzikir</h1>
        <p class="page-head__sub">Al-Ma'tsurat, do'a harian, dan tasbih digital</p>
      </div>
    </div>

    <p v-if="offline" class="notice notice--warning" role="status">
      Mode tersimpan: menampilkan data yang tersimpan di perangkat.
    </p>
    <p v-else-if="content.syncing" class="tiny" role="status">Memeriksa pembaruan data offline…</p>
    <p v-else-if="content.dhikrVersion" class="tiny">
      Data dzikir offline versi {{ content.dhikrVersion }}.
    </p>
    <p v-if="content.error" class="notice notice--error" role="alert">
      {{ content.error }}
      <button class="chip chip--soft" type="button" @click="content.refresh()">Coba lagi</button>
    </p>

    <!-- Kartu Al-Ma'tsurat -->
    <div class="card stack--tight dhikr__mat">
      <div class="row row--nowrap">
        <span class="dhikr__icon" aria-hidden="true">✧</span>
        <div class="dhikr__head-body">
          <p class="card__title">Al-Ma'tsurat</p>
          <p class="tiny">Dibaca pagi &amp; petang</p>
        </div>
        <RouterLink class="tiny dhikr__link" :to="{ name: 'matsurat' }">
          Catat ke Yaumiyah
        </RouterLink>
      </div>

      <div class="dhikr__grid">
        <RouterLink
          class="dhikr__quick"
          :class="{ 'dhikr__quick--on': tab === 'matsurat' && variant === 'sughro' && session === 'pagi' }"
          :to="{ name: 'matsurat', query: { variant: 'sughro', session: 'pagi' } }"
          data-testid="variant-sughro-pagi"
        >
          Sughro pagi
        </RouterLink>
        <RouterLink
          class="dhikr__quick"
          :class="{ 'dhikr__quick--on': tab === 'matsurat' && variant === 'sughro' && session === 'petang' }"
          :to="{ name: 'matsurat', query: { variant: 'sughro', session: 'petang' } }"
          data-testid="variant-sughro-petang"
        >
          Sughro petang
        </RouterLink>
        <RouterLink
          class="dhikr__quick"
          :class="{ 'dhikr__quick--on': tab === 'matsurat' && variant === 'kubro' && session === 'pagi' }"
          :to="{ name: 'matsurat', query: { variant: 'kubro', session: 'pagi' } }"
          data-testid="variant-kubro-pagi"
        >
          Kubro pagi
        </RouterLink>
        <RouterLink
          class="dhikr__quick"
          :class="{ 'dhikr__quick--on': tab === 'matsurat' && variant === 'kubro' && session === 'petang' }"
          :to="{ name: 'matsurat', query: { variant: 'kubro', session: 'petang' } }"
          data-testid="variant-kubro-petang"
        >
          Kubro petang
        </RouterLink>
      </div>
    </div>

    <!-- Kartu Do'a harian -->
    <RouterLink class="card dhikr__doa" :to="{ name: 'doa' }">
      <span class="dhikr__icon" aria-hidden="true">❋</span>
      <span class="dhikr__head-body">
        <span class="card__title">Do'a harian</span>
        <span class="tiny">Doa pilihan dari Al-Qur'an dan sunnah</span>
      </span>
      <span class="dhikr__chevron" aria-hidden="true">›</span>
    </RouterLink>

    <!-- Kartu Tasbih (P6) -->
    <section class="dhikr__tasbih" aria-label="Tasbih">
      <div class="dhikr__tasbih-deco dhikr__tasbih-deco--a" aria-hidden="true" />
      <div class="dhikr__tasbih-deco dhikr__tasbih-deco--b" aria-hidden="true" />

      <div class="row row--between row--nowrap dhikr__tasbih-top">
        <p class="dhikr__tasbih-title">Tasbih</p>
        <span class="dhikr__tasbih-chip">Target {{ TASBIH_TARGET }}</span>
      </div>

      <StateBlock v-if="loading" state="loading" :skeleton-rows="2" title="Memuat tasbih" />

      <StateBlock
        v-else-if="error && tasbihItems.length === 0"
        state="error"
        :message="error"
        action-label="Coba lagi"
        @action="retry"
      />

      <p v-else-if="!activeTasbih" class="dhikr__tasbih-empty">{{ emptyMessage }}</p>

      <template v-else>
        <button
          type="button"
          class="dhikr__ring"
          aria-label="Hitung tasbih"
          @click="tapTasbih"
        >
          <span class="dhikr__ring-inner">
            <span class="dhikr__ring-count" data-testid="tasbih-count">{{ tasbihCount }}</span>
            <span class="dhikr__ring-sub">dari {{ TASBIH_TARGET }}</span>
          </span>
        </button>

        <p class="dhikr__lafaz">
          {{ activeTasbih.title ?? activeTasbih.arabic ?? 'Tasbih' }}
        </p>
        <p class="dhikr__tasbih-source">
          Sumber: {{ activeTasbih.source ?? 'belum dicantumkan' }}
          <template v-if="activeTasbih.verified_by"> · Disetujui: {{ activeTasbih.verified_by }}</template>
        </p>

        <div class="row dhikr__tasbih-actions">
          <button type="button" class="dhikr__tasbih-btn" @click="openTasbih">Ganti dzikir</button>
          <button
            type="button"
            class="dhikr__tasbih-btn dhikr__tasbih-btn--strong"
            :disabled="tasbihCount === 0"
            data-testid="tasbih-reset"
            @click="resetTasbih"
          >
            Reset
          </button>
        </div>
        <p class="dhikr__tasbih-note">Ketuk lingkaran untuk berdzikir</p>
      </template>
    </section>

    <!-- Daftar lengkap doa/matsurat dari dataset -->
    <details class="card dhikr__list-wrap">
      <summary class="card__title">Semua bacaan</summary>

      <div class="stack--tight dhikr__list">
        <div class="row" role="tablist" aria-label="Jenis dzikir">
          <button
            class="chip"
            type="button"
            role="tab"
            data-testid="tab-doa"
            :aria-selected="tab === 'doa'"
            :aria-pressed="tab === 'doa'"
            @click="openDoa"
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
            @click="openTasbih"
          >
            Tasbih
          </button>
        </div>

        <template v-if="tab === 'matsurat'">
          <div class="row" role="group" aria-label="Jenis Al-Ma'tsurat">
            <button
              class="chip chip--soft"
              type="button"
              data-testid="variant-sughro"
              :aria-pressed="variant === 'sughro'"
              @click="variant = 'sughro'"
            >
              Sughro
            </button>
            <button
              class="chip chip--soft"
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
              class="chip chip--soft"
              type="button"
              data-testid="session-pagi"
              :aria-pressed="session === 'pagi'"
              @click="session = 'pagi'"
            >
              Pagi
            </button>
            <button
              class="chip chip--soft"
              type="button"
              data-testid="session-petang"
              :aria-pressed="session === 'petang'"
              @click="session = 'petang'"
            >
              Petang
            </button>
          </div>
        </template>

        <StateBlock v-if="loading" state="loading" :skeleton-rows="3" title="Memuat bacaan" />

        <StateBlock
          v-else-if="error && currentItems.length === 0"
          state="error"
          :message="error"
          action-label="Coba lagi"
          @action="retry"
        />

        <StateBlock v-else-if="currentItems.length === 0" state="empty" :message="emptyMessage" />

        <template v-else>
          <p v-if="error" class="notice notice--error" role="alert">{{ error }}</p>

          <article
            v-for="item in currentItems"
            :key="item.id"
            class="card stack--tight dhikr__item"
            :data-dhikr-id="item.id"
          >
            <p class="card__title">
              <span v-if="tab === 'matsurat'" class="tiny">{{ item.order }}.</span>
              {{ item.title ?? (tab === 'tasbih' ? 'Tasbih' : 'Dzikir') }}
            </p>

            <p v-if="item.arabic" class="arabic dhikr__arabic" lang="ar" dir="rtl">
              {{ item.arabic }}
            </p>
            <p v-if="item.translation" class="dhikr__translation">{{ item.translation }}</p>

            <div v-if="tab === 'tasbih'" class="row">
              <button class="btn btn--sm" type="button" @click="prefs.incrementTasbih(item.id)">
                Hitung
              </button>
              <button
                class="chip chip--soft"
                type="button"
                :disabled="prefs.tasbihCount(item.id) === 0"
                @click="prefs.resetTasbih(item.id)"
              >
                Reset ({{ prefs.tasbihCount(item.id) }})
              </button>
            </div>

            <p class="tiny dhikr__source">
              Sumber: {{ item.source ?? 'belum dicantumkan' }}
              <template v-if="item.verified_by"> · Disetujui: {{ item.verified_by }}</template>
            </p>
          </article>
        </template>
      </div>
    </details>

    <template v-if="tab === 'matsurat'">
      <section
        v-if="canShortcut"
        class="card stack--tight shortcut"
        aria-label="Catat ke Yaumiyah"
        data-testid="yaumiyah-shortcut"
      >
        <p class="card__title">Catat ke Yaumiyah</p>
        <p class="tiny">
          Tandai Al-Ma'tsurat {{ sessionLabel }} hari ini
          <template v-if="shortcut.today">({{ shortcut.today }})</template>.
          Tawaran mencatat tilawah tidak dikirim otomatis; Anda yang memilih.
        </p>

        <div class="row">
          <button
            v-if="!shortcut.alreadyRecorded(session)"
            class="btn btn--sm"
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
            class="chip chip--soft"
            type="button"
            data-testid="open-tilawah"
            @click="openTilawah"
          >
            Catat halaman tilawah
          </button>
        </div>

        <div v-if="tilawahOpen" class="stack--tight shortcut__tilawah" data-testid="tilawah-prompt">
          <p class="tiny">
            Apakah Anda membaca tilawah bersama Al-Ma'tsurat ini? Jumlah halaman tidak
            pernah negatif.
          </p>
          <div class="row">
            <button
              class="btn-round"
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
              class="btn-round"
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
              class="btn btn--sm"
              type="button"
              data-testid="record-tilawah"
              :disabled="shortcut.submittingTilawah || Boolean(tilawahPagesError)"
              @click="onRecordTilawah"
            >
              {{ shortcut.submittingTilawah ? 'Menyimpan…' : 'Catat tilawah' }}
            </button>
            <button class="btn btn--secondary btn--sm" type="button" @click="tilawahOpen = false">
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
        class="card stack--tight"
        aria-label="Catat ke Yaumiyah"
        data-testid="shortcut-guest"
      >
        <p class="card__title">Catat ke Yaumiyah</p>
        <p class="tiny">
          Masuk sebagai peserta untuk mencatat Al-Ma'tsurat pagi/petang ke Yaumiyah.
          Tamu tetap dapat membaca Al-Ma'tsurat secara offline.
        </p>
        <RouterLink
          class="btn btn--secondary btn--sm"
          :to="{ name: 'login', query: { next: route.fullPath } }"
        >
          Masuk
        </RouterLink>
      </section>

      <p v-else-if="shortcut.loading" class="tiny">Memeriksa status Yaumiyah…</p>
      <p v-else-if="shortcut.loadError" class="notice" role="status">
        {{ shortcut.loadError }}
      </p>
    </template>

    <IbadahSettings />
  </section>
</template>

<style scoped>
.dhikr__mat {
  padding: 1rem;
}

.dhikr__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: var(--accent-soft);
  color: var(--accent-primary);
  font-size: 16px;
  flex: 0 0 auto;
}

.dhikr__head-body {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  min-width: 0;
  gap: 0.125rem;
}

.dhikr__link {
  display: inline-flex;
  align-items: center;
  /* WCAG 2.2 2.5.8: target sentuh minimal 24x24 px. */
  min-height: 24px;
  padding: 0 0.25rem;
  color: var(--accent-link);
  font-weight: 700;
  white-space: nowrap;
}

.dhikr__grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.5rem;
}

.dhikr__quick {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 32px;
  border-radius: 12px;
  background: var(--accent-soft);
  color: var(--accent-primary-strong);
  font-size: var(--font-size-tiny);
  font-weight: 600;
  text-decoration: none;
}

.dhikr__quick--on {
  background: var(--accent-soft-strong);
}

.dhikr__doa {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.875rem 1rem;
}

.dhikr__chevron {
  color: var(--text-tertiary);
  font-size: 20px;
  line-height: 1;
  flex: 0 0 auto;
}

/* --- Kartu Tasbih hijau gelap (P6) --- */
.dhikr__tasbih {
  position: relative;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.5rem;
  padding: 1rem 1.125rem 1.25rem;
  border-radius: 26px;
  background: #0f3a2b;
  color: #ffffff;
}

.dhikr__tasbih-deco {
  position: absolute;
  border-radius: 50%;
  pointer-events: none;
}

.dhikr__tasbih-deco--a {
  width: 160px;
  height: 160px;
  right: -30px;
  top: -20px;
  background: rgba(22, 74, 55, 0.55);
}

.dhikr__tasbih-deco--b {
  width: 130px;
  height: 130px;
  left: -20px;
  bottom: -20px;
  background: rgba(22, 74, 55, 0.45);
}

.dhikr__tasbih-top {
  position: relative;
  width: 100%;
}

.dhikr__tasbih-title {
  font-size: var(--font-size-body);
  font-weight: 700;
  color: #ffffff;
}

.dhikr__tasbih-chip {
  display: inline-flex;
  align-items: center;
  min-height: 28px;
  padding: 0 0.875rem;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.14);
  font-size: var(--font-size-tiny);
  font-weight: 600;
  color: #ffffff;
}

.dhikr__tasbih-empty {
  position: relative;
  font-size: var(--font-size-small);
  color: #9fd3bf;
}

.dhikr__ring {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 172px;
  height: 172px;
  margin: 1rem 0 0.5rem;
  border-radius: 50%;
  border: 1px solid rgba(255, 255, 255, 0.55);
  background: rgba(255, 255, 255, 0.05);
  padding: 0;
  cursor: pointer;
  -webkit-tap-highlight-color: transparent;
}

.dhikr__ring:active .dhikr__ring-inner {
  transform: scale(0.97);
}

.dhikr__ring-inner {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  width: 132px;
  height: 132px;
  border-radius: 50%;
  background: #18543f;
  border: 2px solid var(--accent-mid);
  transition: transform 0.1s ease;
}

.dhikr__ring-count {
  font-size: 52px;
  font-weight: 700;
  line-height: 1;
  color: #ffffff;
  font-variant-numeric: tabular-nums;
}

.dhikr__ring-sub {
  font-size: var(--font-size-tiny);
  font-weight: 500;
  color: #9fd3bf;
}

.dhikr__lafaz {
  position: relative;
  font-size: 15px;
  font-weight: 600;
  color: #ffffff;
  text-align: center;
}

.dhikr__tasbih-source {
  position: relative;
  font-size: var(--font-size-tiny);
  font-weight: 500;
  color: #9fd3bf;
  text-align: center;
}

.dhikr__tasbih-actions {
  position: relative;
  width: 100%;
  margin-top: 0.5rem;
}

.dhikr__tasbih-btn {
  flex: 1 1 0;
  min-height: 44px;
  border-radius: 22px;
  border: 1px solid rgba(255, 255, 255, 0.5);
  background: rgba(255, 255, 255, 0.1);
  color: #ffffff;
  font-size: var(--font-size-small);
  font-weight: 600;
}

.dhikr__tasbih-btn--strong {
  background: rgba(255, 255, 255, 0.18);
  border-color: transparent;
  font-weight: 700;
}

.dhikr__tasbih-btn:disabled {
  opacity: 0.5;
}

.dhikr__tasbih-note {
  position: relative;
  font-size: 10px;
  font-weight: 500;
  color: #8fc2ae;
}

/* --- Daftar lengkap --- */
.dhikr__list-wrap {
  padding: 0.875rem 1rem;
}

.dhikr__list {
  margin-top: 0.75rem;
}

.dhikr__arabic {
  font-size: 21px;
}

.dhikr__translation {
  margin: 0;
  font-size: var(--font-size-small);
  color: var(--text-body);
}

.dhikr__source {
  color: var(--text-secondary);
}

.shortcut {
  border-left: 4px solid var(--accent-primary);
}

.shortcut__pages {
  width: 5.5rem;
  text-align: center;
}
</style>
