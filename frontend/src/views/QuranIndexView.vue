<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useBookmarksStore } from '@/stores/bookmarks'
import { useContentStore } from '@/stores/content'
import type { BookmarkItem, QuranJuzInfo, QuranSurahSummary } from '@/types/ibadah'

/**
 * Daftar surah dan juz Al-Qur'an (FR-QRN-01, 02, 05, 06, 08).
 *
 * Pembaca memakai salinan IndexedDB saat offline; saat online versi konten
 * diperiksa dan dataset diganti utuh bila `content_version` naik.
 */
const route = useRoute()
const auth = useAuthStore()
const content = useContentStore()
const bookmarks = useBookmarksStore()

const tab = ref<'surah' | 'juz'>(route.query.tab === 'juz' ? 'juz' : 'surah')
const fetchedSurahs = ref<QuranSurahSummary[]>([])
const loading = ref(true)
const error = ref<string | null>(null)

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
  <section class="quran-index stack">
    <div class="card stack">
      <div>
        <h1>Al-Qur'an</h1>
        <p class="muted">
          114 surah, 6236 ayat, teks Arab dan terjemah Kemenag RI. Sumber teks:
          EQuran.id · Peta juz: AlQuran.cloud.
        </p>
      </div>

      <p v-if="offline" class="notice" role="status">
        Mode offline: menampilkan data yang tersimpan di perangkat.
      </p>
      <p v-if="content.syncing" class="muted" role="status">Memeriksa pembaruan data offline…</p>
      <p v-else-if="content.hasOfflineQuran" class="muted" data-testid="offline-version">
        Tersedia offline (versi {{ content.quranVersion }}).
      </p>
      <p v-if="content.error" class="notice notice--error" role="alert">
        {{ content.error }}
        <button class="chip" type="button" @click="content.refresh()">Coba lagi</button>
      </p>

      <div class="row" role="tablist" aria-label="Navigasi Al-Qur'an">
        <button
          class="chip"
          type="button"
          role="tab"
          data-testid="tab-surah"
          :aria-selected="tab === 'surah'"
          :aria-pressed="tab === 'surah'"
          @click="tab = 'surah'"
        >
          Per surah
        </button>
        <button
          class="chip"
          type="button"
          role="tab"
          data-testid="tab-juz"
          :aria-selected="tab === 'juz'"
          :aria-pressed="tab === 'juz'"
          @click="tab = 'juz'"
        >
          Per juz
        </button>
      </div>
    </div>

    <section v-if="tab === 'surah'" class="card stack" aria-label="Daftar surah">
      <p v-if="loading && surahs.length === 0" class="muted" role="status">Memuat daftar surah…</p>

      <template v-else-if="error && surahs.length === 0">
        <p class="notice notice--error" role="alert">{{ error }}</p>
        <div class="row">
          <button class="btn" type="button" @click="retry">Coba lagi</button>
        </div>
      </template>

      <template v-else-if="surahs.length === 0">
        <p class="muted">Data Al-Qur'an belum tersedia. Coba periksa koneksi lalu muat ulang.</p>
      </template>

      <template v-else>
        <p v-if="error" class="notice" role="status">
          {{ error }}
          <button class="chip" type="button" @click="retry">Coba lagi</button>
        </p>
        <ol class="surah-list">
          <li v-for="surah in surahs" :key="surah.nomor">
            <RouterLink
              class="surah-list__item"
              :to="{ name: 'quran-surah', params: { nomor: surah.nomor } }"
            >
              <span class="surah-list__number">{{ surah.nomor }}</span>
              <span class="surah-list__body">
                <span class="surah-list__name">{{ surah.name }}</span>
                <span class="muted surah-list__meta">
                  {{ surah.translation }} · {{ surah.ayah_count }} ayat
                  <template v-if="surah.revelation"> · {{ surah.revelation }}</template>
                </span>
              </span>
              <span class="surah-list__arabic" lang="ar" dir="rtl">{{ surah.arabic_name }}</span>
            </RouterLink>
          </li>
        </ol>
      </template>
    </section>

    <section v-else class="card stack" aria-label="Daftar juz">
      <p class="muted">
        30 juz. Setiap juz dimulai sesuai pemetaan AlQuran.cloud yang dicatat di
        content_versions.
      </p>
      <ol class="juz-list">
        <li v-for="item in juzList" :key="item.juz">
          <RouterLink
            class="juz-list__item"
            :to="{ name: 'quran-juz', params: { juz: item.juz } }"
          >
            <span class="juz-list__number">Juz {{ item.juz }}</span>
            <span class="muted juz-list__meta">
              {{ juzStartLabel(item) }}
              <template v-if="item.ayah_count > 0"> · {{ item.ayah_count }} ayat</template>
            </span>
          </RouterLink>
        </li>
      </ol>
    </section>

    <section class="card stack" aria-label="Bookmark dan terakhir dibaca">
      <h2>Bookmark &amp; terakhir dibaca</h2>

      <template v-if="auth.isAuthenticated">
        <p v-if="bookmarks.loading" class="muted">Memuat bookmark…</p>
        <p v-else-if="bookmarks.error" class="notice notice--error" role="alert">
          {{ bookmarks.error }}
        </p>

        <p v-if="bookmarks.lastRead" class="muted">
          Terakhir dibaca:
          <RouterLink :to="bookmarkLink(bookmarks.lastRead)">
            {{ bookmarks.lastRead.surah_name ?? 'Surah' }} {{ bookmarks.lastRead.surah }}:{{
              bookmarks.lastRead.ayah
            }}
          </RouterLink>
        </p>

        <p v-if="bookmarks.bookmarks.length === 0 && !bookmarks.loading" class="muted">
          Belum ada bookmark. Buka surah lalu tekan "Bookmark" pada ayat.
        </p>

        <ul v-else class="bookmark-list">
          <li v-for="item in bookmarks.bookmarks" :key="item.id" class="bookmark-list__item">
            <RouterLink :to="bookmarkLink(item)">
              {{ item.surah_name ?? 'Surah' }} {{ item.surah }}:{{ item.ayah }}
            </RouterLink>
            <span v-if="item.note" class="muted"> — {{ item.note }}</span>
            <button
              class="chip"
              type="button"
              :disabled="bookmarks.isRemoving(item.id)"
              @click="bookmarks.remove(item.id)"
            >
              {{ bookmarks.isRemoving(item.id) ? 'Menghapus…' : 'Hapus' }}
            </button>
          </li>
        </ul>
      </template>

      <template v-else>
        <p class="muted">
          Bookmark dan terakhir dibaca tersimpan privat di akun dan tersinkron di semua
          perangkat. Sebagai tamu, bacaan dapat dibaca offline tanpa sinkronisasi.
        </p>
        <RouterLink
          class="btn btn--secondary"
          :to="{ name: 'login', query: { next: route.fullPath } }"
        >
          Masuk untuk bookmark
        </RouterLink>
      </template>
    </section>

    <p class="muted quran-index__attribution">
      Teks Arab dan terjemah: EQuran.id (standar Kemenag RI). Pembagian juz:
      AlQuran.cloud. Konten disimpan di server sendiri dan di IndexedDB perangkat.
    </p>
  </section>
</template>

<style scoped>
.surah-list,
.juz-list,
.bookmark-list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.surah-list li + li,
.juz-list li + li,
.bookmark-list li + li {
  border-top: 1px solid var(--surface-field-border);
}

.surah-list__item,
.juz-list__item {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-height: var(--touch-target);
  padding: 0.75rem 0;
  color: var(--text-primary);
}

.surah-list__number {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 2rem;
  height: 2rem;
  border-radius: var(--radius-pill);
  background: var(--surface-secondary-button);
  font-size: 0.8125rem;
  font-weight: 600;
}

.surah-list__body {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  min-width: 0;
}

.surah-list__name {
  font-weight: 600;
}

.surah-list__meta,
.juz-list__meta {
  font-size: 0.8125rem;
}

.surah-list__arabic {
  font-size: 1.5rem;
  font-family: "Scheherazade New", "Amiri", "Noto Naskh Arabic", "Traditional Arabic", serif;
}

.juz-list__item {
  flex-direction: column;
  align-items: flex-start;
  gap: 0.125rem;
}

.juz-list__number {
  font-weight: 600;
}

.bookmark-list__item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  padding: 0.625rem 0;
}

.quran-index__attribution {
  font-size: 0.8125rem;
}
</style>
