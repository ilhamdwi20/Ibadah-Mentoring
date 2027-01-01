<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import AyahCard from '@/components/AyahCard.vue'
import StateBlock from '@/components/StateBlock.vue'
import { useAuthStore } from '@/stores/auth'
import { useBookmarksStore } from '@/stores/bookmarks'
import { useContentStore } from '@/stores/content'
import { usePrefsStore } from '@/stores/prefs'
import { useYaumiyahShortcutStore } from '@/stores/yaumiyahShortcut'
import type { QuranAyah, QuranSurahDetail } from '@/types/ibadah'

/**
 * Pembaca surah dan juz (FR-QRN-01, 02, 06, 08, 09).
 *
 * - Loading/error state jelas dan tombol coba lagi.
 * - Offline memakai dataset IndexedDB.
 * - Bookmark dan terakhir dibaca: tamu diminta masuk tanpa sinkronisasi
 *   (UAT-02); pengguna login tersimpan privat di server.
 * - Audio murottal dari CDN: gagal memutar menampilkan pesan dan tombol coba lagi.
 */
const route = useRoute()
const auth = useAuthStore()
const bookmarks = useBookmarksStore()
const content = useContentStore()
const prefs = usePrefsStore()
const shortcut = useYaumiyahShortcutStore()

/** Kartu "Catat tilawah" (P14): jumlah halaman + catat ke yaumiyah. */
const tilawahPages = ref<number>(2)
const tilawahBusy = ref(false)
const tilawahMessage = ref<string | null>(null)

async function catatTilawah(): Promise<void> {
  tilawahBusy.value = true
  tilawahMessage.value = null
  try {
    const result = await shortcut.recordTilawah(Math.max(1, Math.floor(tilawahPages.value)), 'pagi')
    tilawahMessage.value = result.message ?? (result.ok ? 'Tilawah dicatat.' : null)
  } finally {
    tilawahBusy.value = false
  }
}

const kind = computed<'surah' | 'juz'>(() => (route.name === 'quran-juz' ? 'juz' : 'surah'))
const surahNumber = computed(() => Number(route.params.nomor ?? 0))
const juzNumber = computed(() => Number(route.params.juz ?? 0))

const surah = ref<QuranSurahDetail | null>(null)
const ayahs = ref<QuranAyah[]>([])
const loading = ref(true)
const error = ref<string | null>(null)

const showTranslation = ref(true)
const showLatin = ref(false)
const showTafsir = ref(false)
const showTajwid = ref(false)

const feedback = ref<string | null>(null)
const loginPrompt = ref<string | null>(null)

const playingKey = ref<string | null>(null)
const audioErrorKey = ref<string | null>(null)
const audioError = ref<string | null>(null)

let currentAudio: HTMLAudioElement | null = null
let loadGeneration = 0
let mounted = false

const offline = computed(
  () =>
    content.isOffline ||
    (typeof navigator !== 'undefined' && navigator.onLine === false),
)

const prevSurah = computed(() =>
  kind.value === 'surah' && surahNumber.value > 1 ? surahNumber.value - 1 : null,
)
const nextSurah = computed(() =>
  kind.value === 'surah' && surahNumber.value < 114 ? surahNumber.value + 1 : null,
)
const prevJuz = computed(() =>
  kind.value === 'juz' && juzNumber.value > 1 ? juzNumber.value - 1 : null,
)
const nextJuz = computed(() =>
  kind.value === 'juz' && juzNumber.value < 30 ? juzNumber.value + 1 : null,
)

const lastReadLink = computed(() => {
  const item = bookmarks.lastRead

  if (!item || item.surah === null || item.ayah === null) return null

  return {
    name: 'quran-surah',
    params: { nomor: item.surah },
    hash: `#ayah-${item.surah}-${item.ayah}`,
  }
})

function ayahKey(ayah: QuranAyah): string {
  return `${ayah.surah}:${ayah.ayah}`
}

function scrollToHash(): void {
  if (typeof document === 'undefined' || !route.hash) return

  let id = route.hash.slice(1)

  try {
    id = decodeURIComponent(id)
  } catch {
    // Hash tidak lengkap (mis. #%) tetap dicoba apa adanya tanpa melempar galat.
  }

  const target = document.getElementById(id)

  if (target && typeof target.scrollIntoView === 'function') {
    target.scrollIntoView({ block: 'start' })
  }
}

async function load(): Promise<void> {
  loadGeneration += 1
  const generation = loadGeneration

  loading.value = true
  error.value = null
  feedback.value = null
  stopAudio()
  surah.value = null
  ayahs.value = []

  try {
    if (kind.value === 'surah') {
      const found = await content.findSurah(surahNumber.value)

      if (generation !== loadGeneration) return

      surah.value = found
      ayahs.value = found.ayahs
    } else {
      const payload = await content.findJuz(juzNumber.value)

      if (generation !== loadGeneration) return

      ayahs.value = payload.ayahs
    }

    if (auth.isAuthenticated) {
      void bookmarks.load()
    }
  } catch (caught) {
    if (generation !== loadGeneration) return

    error.value =
      caught instanceof Error ? caught.message : "Tidak dapat memuat data Al-Qur'an."
  } finally {
    if (generation === loadGeneration) {
      loading.value = false
      await nextTick()
      scrollToHash()
    }
  }
}

onMounted(async () => {
  mounted = true
  void content.refresh()
  await load()
})

watch(
  () => [route.name, route.params.nomor, route.params.juz],
  () => {
    if (mounted) void load()
  },
)

// Sesi dapat pulih setelah komponen dipasang (mis. restore selesai belakangan).
watch(
  () => auth.isAuthenticated,
  (isAuthenticated) => {
    if (!mounted) return

    if (isAuthenticated) {
      void bookmarks.load()
    } else {
      bookmarks.reset()
    }
  },
)

watch(
  () => route.hash,
  () => {
    void nextTick().then(scrollToHash)
  },
)

// Dataset offline diganti utuh saat versi naik -> muat ulang isi pembaca.
watch(
  () => content.quranVersion,
  (version, previous) => {
    if (mounted && version && previous && version !== previous) {
      void load()
    }
  },
)

function stopAudio(): void {
  if (currentAudio) {
    try {
      currentAudio.pause()
    } catch {
      // Abaikan.
    }
    currentAudio = null
  }

  playingKey.value = null
}

function markAudioError(key: string): void {
  audioErrorKey.value = key
  audioError.value = 'Gagal memutar audio. Periksa koneksi lalu coba lagi.'
  stopAudio()
}

function onAudio(ayah: QuranAyah): void {
  const key = ayahKey(ayah)

  if (playingKey.value === key) {
    stopAudio()

    return
  }

  stopAudio()
  audioErrorKey.value = null
  audioError.value = null

  if (!ayah.audio_url) return

  try {
    const player = new Audio(ayah.audio_url)
    currentAudio = player
    playingKey.value = key

    player.onended = () => {
      if (currentAudio === player) stopAudio()
    }

    player.onerror = () => {
      if (currentAudio === player || playingKey.value === key) {
        markAudioError(key)
      }
    }

    const playback = player.play()

    if (playback && typeof playback.catch === 'function') {
      void playback.catch(() => {
        if (playingKey.value === key) markAudioError(key)
      })
    }
  } catch {
    markAudioError(key)
  }
}

async function onBookmark(ayah: QuranAyah): Promise<void> {
  loginPrompt.value = null
  feedback.value = null

  if (!auth.isAuthenticated) {
    // UAT-02: tamu hanya diminta masuk; tidak ada permintaan API.
    loginPrompt.value = 'Masuk untuk menyimpan bookmark di semua perangkat Anda.'
    return
  }

  const wasBookmarked = bookmarks.isBookmarked(ayah.surah, ayah.ayah)
  const result = await bookmarks.toggle(ayah.surah, ayah.ayah)

  if (result.busy) return

  if (result.needsLogin) {
    loginPrompt.value = result.message ?? 'Masuk untuk menyimpan bookmark.'
    return
  }

  if (!result.ok) {
    feedback.value = result.message ?? 'Bookmark gagal diperbarui.'
    return
  }

  feedback.value = wasBookmarked ? 'Bookmark dihapus.' : 'Bookmark disimpan.'
}

async function onLastRead(ayah: QuranAyah): Promise<void> {
  loginPrompt.value = null
  feedback.value = null

  if (!auth.isAuthenticated) {
    loginPrompt.value = 'Masuk untuk menyimpan terakhir dibaca di semua perangkat Anda.'
    return
  }

  const result = await bookmarks.setLastRead(ayah.surah, ayah.ayah)

  if (result.needsLogin) {
    loginPrompt.value = result.message ?? 'Masuk untuk menyimpan terakhir dibaca.'
    return
  }

  feedback.value =
    result.message ??
    (result.ok
      ? `Terakhir dibaca: ${surah.value?.name ?? `Surah ${ayah.surah}`} ${ayah.surah}:${ayah.ayah}.`
      : 'Terakhir dibaca gagal disimpan.')
}

function toggleDark(): void {
  prefs.setDarkMode(!prefs.darkMode)
}

function decreaseFont(): void {
  prefs.setArabicFontSize(prefs.arabicFontSize - 2)
}

function increaseFont(): void {
  prefs.setArabicFontSize(prefs.arabicFontSize + 2)
}

onBeforeUnmount(() => {
  mounted = false
  loadGeneration += 1
  stopAudio()
})
</script>

<template>
  <section class="reader page">
    <div class="row">
      <RouterLink
        class="back-pill"
        :to="{ name: 'quran-index', query: kind === 'juz' ? { tab: 'juz' } : undefined }"
      >
        ‹ Daftar surah &amp; juz
      </RouterLink>
    </div>

    <p v-if="offline" class="notice" role="status">
      Mode offline: membaca dari data yang tersimpan di perangkat.
    </p>
    <p v-else-if="content.hasOfflineQuran" class="muted">
      Data offline versi {{ content.quranVersion }} tersedia di perangkat ini.
    </p>

    <header v-if="kind === 'surah' && surah" class="card stack reader__head">
      <p class="muted reader__meta">
        Surah {{ surah.nomor }}
        <template v-if="surah.revelation"> · {{ surah.revelation }}</template>
        · {{ surah.ayah_count }} ayat
      </p>
      <div class="row reader__title-row">
        <h1>{{ surah.name }}</h1>
        <span class="reader__arabic-name" lang="ar" dir="rtl">{{ surah.arabic_name }}</span>
      </div>
      <p class="muted">{{ surah.translation }}</p>

      <nav class="row" aria-label="Navigasi surah">
        <RouterLink
          v-if="prevSurah"
          class="chip"
          :to="{ name: 'quran-surah', params: { nomor: prevSurah } }"
        >
          ← Surah {{ prevSurah }}
        </RouterLink>
        <RouterLink
          v-if="nextSurah"
          class="chip"
          :to="{ name: 'quran-surah', params: { nomor: nextSurah } }"
        >
          Surah {{ nextSurah }} →
        </RouterLink>
      </nav>
    </header>

    <header v-else-if="kind === 'juz'" class="card stack reader__head">
      <h1>Juz {{ juzNumber }}</h1>
      <nav class="row" aria-label="Navigasi juz">
        <RouterLink
          v-if="prevJuz"
          class="chip"
          :to="{ name: 'quran-juz', params: { juz: prevJuz } }"
        >
          ← Juz {{ prevJuz }}
        </RouterLink>
        <RouterLink
          v-if="nextJuz"
          class="chip"
          :to="{ name: 'quran-juz', params: { juz: nextJuz } }"
        >
          Juz {{ nextJuz }} →
        </RouterLink>
      </nav>
    </header>

    <div class="card stack">
      <div class="row" role="group" aria-label="Tampilan bacaan">
        <button
          class="chip"
          type="button"
          :aria-pressed="showTranslation"
          @click="showTranslation = !showTranslation"
        >
          Terjemah
        </button>
        <button
          class="chip"
          type="button"
          :aria-pressed="showLatin"
          @click="showLatin = !showLatin"
        >
          Latin
        </button>
        <button
          class="chip"
          type="button"
          :aria-pressed="showTafsir"
          @click="showTafsir = !showTafsir"
        >
          Tafsir
        </button>
        <button
          class="chip"
          type="button"
          :aria-pressed="showTajwid"
          @click="showTajwid = !showTajwid"
        >
          Tajwid
        </button>
      </div>

      <div class="row" role="group" aria-label="Tampilan dan huruf">
        <button class="chip" type="button" :aria-pressed="prefs.darkMode" @click="toggleDark">
          Mode gelap: {{ prefs.darkMode ? 'Aktif' : 'Nonaktif' }}
        </button>
        <button
          class="chip"
          type="button"
          aria-label="Perkecil ukuran huruf Arab"
          @click="decreaseFont"
        >
          A-
        </button>
        <span class="muted reader__font">{{ prefs.arabicFontSize }}px</span>
        <button
          class="chip"
          type="button"
          aria-label="Perbesar ukuran huruf Arab"
          @click="increaseFont"
        >
          A+
        </button>
      </div>

      <p v-if="feedback" class="notice" role="status">{{ feedback }}</p>
      <div v-if="loginPrompt" class="notice" role="status" data-testid="login-prompt">
        {{ loginPrompt }}
        <RouterLink :to="{ name: 'login', query: { next: route.fullPath } }">Masuk</RouterLink>
      </div>

      <p v-if="auth.isAuthenticated && lastReadLink" class="muted">
        Terakhir dibaca:
        <RouterLink :to="lastReadLink">
          {{ bookmarks.lastRead?.surah_name ?? 'Surah' }} {{ bookmarks.lastRead?.surah }}:{{
            bookmarks.lastRead?.ayah
          }}
        </RouterLink>
      </p>
      <p v-if="auth.isAuthenticated && bookmarks.error" class="notice" role="alert">
        {{ bookmarks.error }}
      </p>

      <p v-if="content.error && !error" class="notice" role="status">
        {{ content.error }}
        <button class="chip" type="button" @click="content.refresh()">Coba lagi</button>
      </p>
    </div>

    <section class="reader__ayahs" aria-label="Ayat">
      <StateBlock v-if="loading" state="loading" :skeleton-rows="3" title="Memuat bacaan" />

      <StateBlock
        v-else-if="error"
        state="error"
        :message="error"
        action-label="Coba lagi"
        @action="load"
      />

      <StateBlock
        v-else-if="ayahs.length === 0"
        state="empty"
        message="Belum ada ayat yang dapat ditampilkan untuk bagian ini."
      />

      <template v-else>
        <AyahCard
          v-for="ayah in ayahs"
          :id="`ayah-${ayah.surah}-${ayah.ayah}`"
          :key="ayahKey(ayah)"
          :ayah="ayah"
          :bookmarked="bookmarks.isBookmarked(ayah.surah, ayah.ayah)"
          :bookmark-busy="bookmarks.isBusy(ayah.surah, ayah.ayah)"
          :show-translation="showTranslation"
          :show-latin="showLatin"
          :show-tafsir="showTafsir"
          :show-tajwid="showTajwid"
          :is-playing="playingKey === ayahKey(ayah)"
          :audio-error="audioErrorKey === ayahKey(ayah) ? audioError : null"
          @bookmark="onBookmark"
          @last-read="onLastRead"
          @audio="onAudio"
          @tafsir="showTafsir = !showTafsir"
        />
      </template>
    </section>

    <p class="tiny reader__attribution">
      Teks Arab dan terjemah Kemenag RI: EQuran.id. Peta juz: AlQuran.cloud. Audio
      murottal diputar dari CDN saat online.
    </p>

    <!-- Kartu "Catat tilawah" (P14) -->
    <div v-if="auth.isAuthenticated" class="card card--accent reader__tilawah">
      <div class="reader__tilawah-deco" aria-hidden="true" />
      <p class="reader__tilawah-title">Baru membaca? Catat {{ tilawahPages }} halaman tilawah</p>
      <p class="reader__tilawah-sub">Menambah capaian tilawah hari ini</p>
      <div class="row reader__tilawah-actions">
        <button
          type="button"
          class="btn-round reader__tilawah-step"
          aria-label="Kurangi halaman"
          @click="tilawahPages = Math.max(1, tilawahPages - 1)"
        >
          −
        </button>
        <span class="reader__tilawah-count">{{ tilawahPages }}</span>
        <button
          type="button"
          class="btn-round reader__tilawah-step"
          aria-label="Tambah halaman"
          @click="tilawahPages = Math.min(999, tilawahPages + 1)"
        >
          +
        </button>
        <button
          type="button"
          class="btn btn--sm reader__tilawah-btn"
          :disabled="tilawahBusy || shortcut.submittingTilawah"
          @click="catatTilawah"
        >
          {{ tilawahBusy || shortcut.submittingTilawah ? 'Menyimpan…' : 'Catat' }}
        </button>
      </div>
      <p v-if="tilawahMessage" class="reader__tilawah-msg" role="status">{{ tilawahMessage }}</p>
      <p v-if="shortcut.error" class="reader__tilawah-msg" role="alert">{{ shortcut.error }}</p>
    </div>

    <p class="tiny reader__offline-note">Tersedia offline · baca kapan saja</p>
  </section>
</template>

<style scoped>
.reader__meta {
  margin: 0;
  font-size: 0.875rem;
}

.reader__title-row {
  justify-content: space-between;
  align-items: baseline;
}

.reader__title-row h1 {
  margin: 0;
}

.reader__arabic-name {
  font-size: 1.75rem;
  font-family: "Scheherazade New", "Amiri", "Noto Naskh Arabic", "Traditional Arabic", serif;
}

.reader__font {
  font-size: 0.8125rem;
}

.reader__attribution {
  font-size: 0.8125rem;
}

.reader__tilawah {
  position: relative;
  overflow: hidden;
  padding: 1rem 1.125rem 1.125rem;
  border-radius: var(--radius-card-lg);
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  /* Kartu selalu hijau gelap (Figma) di kedua tema. */
  background: #1b5741;
  border-color: #1b5741;
  color: #ffffff;
}

.reader__tilawah-deco {
  position: absolute;
  right: -20px;
  top: -18px;
  width: 130px;
  height: 130px;
  border-radius: 50%;
  background: var(--accent-decor);
  pointer-events: none;
}

.reader__tilawah-title {
  position: relative;
  font-size: var(--font-size-body);
  font-weight: 600;
  color: #ffffff;
}

.reader__tilawah-sub {
  position: relative;
  font-size: var(--font-size-tiny);
  color: #bfe3d5;
}

.reader__tilawah-actions {
  position: relative;
  align-items: center;
  gap: 0.625rem;
}

.reader__tilawah-step {
  background: rgba(255, 255, 255, 0.18);
  color: #ffffff;
}

.reader__tilawah-count {
  min-width: 1.5rem;
  text-align: center;
  font-size: 15px;
  font-weight: 700;
  color: #ffffff;
}

.reader__tilawah-btn {
  margin-left: auto;
  background: #ffffff;
  /* Latar tombol putih di kedua tema, jadi teks memakai hijau tua tetap
     (bukan --accent-primary-strong yang gelap di mode gelap). */
  color: #0f3a2b;
  border: 0;
}

.reader__tilawah-msg {
  position: relative;
  font-size: var(--font-size-tiny);
  color: #bfe3d5;
}

.reader__offline-note {
  text-align: center;
  color: var(--text-tertiary);
}
</style>
