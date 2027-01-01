<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { useAuthStore } from '@/stores/auth'
import { useBookmarksStore } from '@/stores/bookmarks'
import { useContentStore } from '@/stores/content'
import type { BookmarkItem, QuranJuzInfo, QuranSurahSummary } from '@/types/ibadah'

/**
 * P5 Al-Qur'an (FR-QRN-01, 02, 05, 06, 08).
 *
 * - Segmented Surat / Juz / Bookmark (Figma).
 * - Kartu "Terakhir dibaca" dengan tombol "Lanjut" (login).
 * - Daftar surah/juz dari salinan IndexedDB sehingga tetap tampil saat offline;
 *   saat online versi konten diperiksa dan dataset diganti utuh bila
 *   content_version naik.
 */
const route = useRoute()
const auth = useAuthStore()
const content = useContentStore()
const bookmarks = useBookmarksStore()

type Tab = 'surah' | 'juz' | 'bookmark'

const initialTab = (): Tab => {
  if (route.query.tab === 'juz') return 'juz'
  if (route.query.tab === 'bookmark') return 'bookmark'
  return 'surah'
}

const tab = ref<Tab>(initialTab())
const fetchedSurahs = ref<QuranSurahSummary[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const query = ref('')

const surahs = computed<QuranSurahSummary[]>(() => {
  if (content.quran) {
    return content.quran.data.surahs.map((surah) => ({
      nomor: surah.nomor,
      name: surah.name,
      arabic_name: surah.arabic_name,
      translation: surah.translation,
      ayah_count: surah.ayah_count,
      revelation: surah.revelation,
    }))
  }

  return fetchedSurahs.value
})

const filteredSurahs = computed(() => {
  const needle = query.value.trim().toLowerCase()
  if (!needle) return surahs.value
  return surahs.value.filter(
    (surah) =>
      surah.name.toLowerCase().includes(needle) ||
      (surah.translation ?? '').toLowerCase().includes(needle) ||
      String(surah.nomor) === needle,
  )
})

const juzList = computed<QuranJuzInfo[]>(() => {
  const stored = content.quran?.data.juz ?? []

  if (stored.length > 0) return stored

  return Array.from({ length: 30 }, (_, index) => ({
    juz: index + 1,
    start: null,
    ayah_count: 0,
  }))
})

const offline = computed(
  () =>
    content.isOffline ||
    (typeof navigator !== 'undefined' && navigator.onLine === false),
)

function juzStartLabel(item: QuranJuzInfo): string {
  if (!item.start) return ''

  const surah = surahs.value.find((entry) => entry.nomor === item.start?.surah)

  return `Mulai: ${surah?.name ?? `Surah ${item.start.surah}`} ayat ${item.start.ayah}`
}

function bookmarkLink(item: BookmarkItem) {
  const surah = item.surah ?? 1
  const ayah = item.ayah ?? 1

  return {
    name: 'quran-surah',
    params: { nomor: surah },
    hash: `#ayah-${surah}-${ayah}`,
  }
}

function lastReadLabel(item: BookmarkItem): string {
  const surah =
    item.surah_name ?? surahs.value.find((s) => s.nomor === item.surah)?.name ?? 'Surah'
  return `${surah} · ${item.ayah ?? '—'}`
}

async function load(): Promise<void> {
  loading.value = true
  error.value = null

  try {
    fetchedSurahs.value = await content.listSurahs()
  } catch (caught) {
    error.value =
      caught instanceof Error ? caught.message : "Tidak dapat memuat data Al-Qur'an."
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

  if (auth.isAuthenticated) {
    void bookmarks.load()
  }
})

// Sesi dapat pulih setelah komponen dipasang (mis. restore selesai belakangan).
watch(
  () => auth.isAuthenticated,
  (isAuthenticated) => {
    if (isAuthenticated) {
      void bookmarks.load()
    } else {
      bookmarks.reset()
    }
  },
)

// Dataset baru selesai diunduh di latar belakang -> segarkan daftar dari
// salinan offline dan buang pesan galat jaringan sebelumnya.
watch(
  () => content.quranVersion,
  (version) => {
    if (version) {
      error.value = null
      loading.value = false
    }
  },
)
</script>

<template>
  <section class="page quran-index">
    <div class="page-head">
      <div>
        <h1>Al-Qur'an</h1>
        <p class="page-head__sub">Baca, dengarkan, dan renungkan ayat</p>
      </div>
    </div>

    <div class="segmented" role="tablist" aria-label="Navigasi Al-Qur'an">
      <button
        class="segmented__item"
        type="button"
        role="tab"
        data-testid="tab-surah"
        :aria-selected="tab === 'surah'"
        :aria-pressed="tab === 'surah'"
        @click="tab = 'surah'"
      >
        Surat
      </button>
      <button
        class="segmented__item"
        type="button"
        role="tab"
        data-testid="tab-juz"
        :aria-selected="tab === 'juz'"
        :aria-pressed="tab === 'juz'"
        @click="tab = 'juz'"
      >
        Juz
      </button>
      <button
        class="segmented__item"
        type="button"
        role="tab"
        :aria-selected="tab === 'bookmark'"
        :aria-pressed="tab === 'bookmark'"
        @click="tab = 'bookmark'"
      >
        Bookmark
      </button>
    </div>

    <p v-if="offline" class="notice notice--warning" role="status">
      Mode tersimpan: menampilkan data yang tersimpan di perangkat.
    </p>
    <p v-else-if="content.syncing" class="tiny" role="status">Memeriksa pembaruan data offline…</p>
    <p v-else-if="content.hasOfflineQuran" class="tiny" data-testid="offline-version">
      Tersedia offline (versi {{ content.quranVersion }}).
    </p>
    <p v-if="content.error" class="notice notice--error" role="alert">
      {{ content.error }}
      <button class="chip" type="button" @click="content.refresh()">Coba lagi</button>
    </p>

    <!-- Kartu "Terakhir dibaca" -->
    <RouterLink
      v-if="auth.isAuthenticated && bookmarks.lastRead"
      class="card card--soft quran-index__last"
      :to="bookmarkLink(bookmarks.lastRead)"
    >
      <span class="quran-index__last-icon" aria-hidden="true">◫</span>
      <span class="quran-index__last-body">
        <span class="quran-index__last-label">Terakhir dibaca</span>
        <span class="quran-index__last-title">{{ lastReadLabel(bookmarks.lastRead) }}</span>
      </span>
      <span class="chip">Lanjut</span>
    </RouterLink>

    <!-- Tab: Surat -->
    <template v-if="tab === 'surah'">
      <label class="visually-hidden" for="surah-search">Cari surah</label>
      <input
        id="surah-search"
        v-model="query"
        class="field"
        type="search"
        placeholder="Cari surah"
        autocomplete="off"
      />

      <StateBlock v-if="loading && surahs.length === 0" state="loading" :skeleton-rows="4" title="Memuat daftar surah" />

      <StateBlock
        v-else-if="error && surahs.length === 0"
        state="error"
        :message="error"
        action-label="Coba lagi"
        @action="retry"
      />

      <StateBlock
        v-else-if="surahs.length === 0"
        state="empty"
        message="Data Al-Qur'an belum tersedia. Coba periksa koneksi lalu muat ulang."
      />

      <StateBlock
        v-else-if="filteredSurahs.length === 0"
        state="empty"
        message="Tidak ada surah yang cocok dengan pencarian."
      />

      <div v-else class="card card--flat quran-index__list" aria-label="Daftar surah">
        <RouterLink
          v-for="surah in filteredSurahs"
          :key="surah.nomor"
          class="list-row list-row--interactive quran-index__row"
          :to="{ name: 'quran-surah', params: { nomor: surah.nomor } }"
        >
          <span class="quran-index__nomor">{{ surah.nomor }}</span>
          <span class="quran-index__row-body">
            <span class="card__title">{{ surah.name }}</span>
            <span class="tiny">
              {{ surah.translation }} · {{ surah.ayah_count }} ayat
              <template v-if="surah.revelation"> · {{ surah.revelation }}</template>
            </span>
          </span>
          <span class="quran-index__arabic" lang="ar" dir="rtl">{{ surah.arabic_name }}</span>
        </RouterLink>
      </div>
    </template>

    <!-- Tab: Juz -->
    <template v-else-if="tab === 'juz'">
      <p class="tiny">
        30 juz. Setiap juz dimulai sesuai pemetaan AlQuran.cloud yang dicatat di
        content_versions.
      </p>
      <div class="card card--flat quran-index__list" aria-label="Daftar juz">
        <RouterLink
          v-for="item in juzList"
          :key="item.juz"
          class="list-row list-row--interactive quran-index__row"
          :to="{ name: 'quran-juz', params: { juz: item.juz } }"
        >
          <span class="quran-index__juz">Juz {{ item.juz }}</span>
          <span class="quran-index__row-body">
            <span class="tiny">{{ juzStartLabel(item) }}</span>
            <span v-if="item.ayah_count > 0" class="tiny">{{ item.ayah_count }} ayat</span>
          </span>
          <span class="quran-index__chevron" aria-hidden="true">›</span>
        </RouterLink>
      </div>
    </template>

    <!-- Tab: Bookmark -->
    <template v-else>
      <template v-if="auth.isAuthenticated">
        <StateBlock v-if="bookmarks.loading" state="loading" :skeleton-rows="3" title="Memuat bookmark" />
        <StateBlock
          v-else-if="bookmarks.error"
          state="error"
          :message="bookmarks.error"
          action-label="Coba lagi"
          @action="bookmarks.load()"
        />
        <StateBlock
          v-else-if="bookmarks.bookmarks.length === 0"
          state="empty"
          message="Belum ada bookmark. Buka surah lalu tekan &quot;Tandai&quot; pada ayat."
        />
        <div v-else class="card card--flat quran-index__list" aria-label="Daftar bookmark">
          <div
            v-for="item in bookmarks.bookmarks"
            :key="item.id"
            class="list-row quran-index__row quran-index__row--bookmark"
          >
            <RouterLink class="quran-index__row-body" :to="bookmarkLink(item)">
              <span class="card__title">
                {{ item.surah_name ?? 'Surah' }} {{ item.surah }}:{{ item.ayah }}
              </span>
              <span v-if="item.note" class="tiny">{{ item.note }}</span>
            </RouterLink>
            <button
              class="chip chip--soft"
              type="button"
              :disabled="bookmarks.isRemoving(item.id)"
              @click="bookmarks.remove(item.id)"
            >
              {{ bookmarks.isRemoving(item.id) ? 'Menghapus…' : 'Hapus' }}
            </button>
          </div>
        </div>
      </template>

      <template v-else>
        <StateBlock
          state="empty"
          title="Masuk untuk bookmark"
          message="Bookmark dan terakhir dibaca tersimpan privat di akun dan tersinkron di semua perangkat. Sebagai tamu, bacaan dapat dibaca offline tanpa sinkronisasi."
        />
        <RouterLink
          class="btn btn--secondary btn--block"
          :to="{ name: 'login', query: { next: route.fullPath } }"
        >
          Masuk untuk bookmark
        </RouterLink>
      </template>
    </template>

    <p class="tiny">
      Sumber: EQuran.id · tersedia offline. Teks Arab dan terjemah Kemenag RI; pembagian juz
      AlQuran.cloud.
    </p>
  </section>
</template>

<style scoped>
.quran-index__last {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.875rem 1rem;
  border-radius: var(--radius-card);
  background: var(--accent-soft);
  border-color: var(--accent-soft-strong);
}

.quran-index__last-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: #ffffff;
  color: var(--accent-primary);
  font-size: 18px;
  flex: 0 0 auto;
}

.quran-index__last-body {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  min-width: 0;
}

.quran-index__last-label {
  font-size: 11px;
  font-weight: 500;
  color: #3e6b58;
}

.quran-index__last-title {
  font-size: 14px;
  font-weight: 700;
  color: var(--accent-primary-strong);
}

.quran-index__list {
  padding: 0;
}

.quran-index__row {
  gap: 0.75rem;
  min-height: 56px;
}

.quran-index__row--bookmark {
  justify-content: space-between;
}

.quran-index__nomor {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 30px;
  height: 30px;
  border-radius: 10px;
  background: var(--accent-soft);
  color: var(--accent-primary);
  font-size: 12px;
  font-weight: 700;
}

.quran-index__row-body {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  min-width: 0;
  gap: 0.125rem;
}

.quran-index__arabic {
  font-size: 20px;
  font-family: 'Scheherazade New', 'Amiri', 'Noto Naskh Arabic', 'Traditional Arabic', serif;
  color: var(--text-primary);
  flex: 0 0 auto;
}

.quran-index__juz {
  font-size: var(--font-size-body);
  font-weight: 700;
  color: var(--text-primary);
  flex: 0 0 4.5rem;
}

.quran-index__chevron {
  color: var(--text-tertiary);
  font-size: 20px;
  line-height: 1;
  flex: 0 0 auto;
}
</style>
