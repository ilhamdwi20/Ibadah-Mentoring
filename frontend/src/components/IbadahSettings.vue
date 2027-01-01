<script setup lang="ts">
import { ref } from 'vue'
import { useContentStore } from '@/stores/content'
import { usePrefsStore } from '@/stores/prefs'
import { ARABIC_FONT_MAX, ARABIC_FONT_MIN } from '@/stores/prefs'

/**
 * Pengaturan tampilan dan cache offline (FR-QRN-08).
 *
 * - Dark mode dan ukuran font Arab tersimpan di perangkat.
 * - "Hapus cache offline" hanya menghapus salinan IndexedDB (bacaan & jadwal);
 *   bookmark, preferensi, dan data lain di server tidak dihapus.
 */
const prefs = usePrefsStore()
const content = useContentStore()

const confirming = ref(false)
const clearedMessage = ref<string | null>(null)

function toggleDark(): void {
  prefs.setDarkMode(!prefs.darkMode)
}

function decreaseFont(): void {
  prefs.setArabicFontSize(prefs.arabicFontSize - 2)
}

function increaseFont(): void {
  prefs.setArabicFontSize(prefs.arabicFontSize + 2)
}

async function clearCache(): Promise<void> {
  await content.clearLocalContent()
  confirming.value = false
  clearedMessage.value =
    'Cache offline dihapus dari perangkat. Data server (bookmark, preferensi, catatan Yaumiyah) tidak terhapus.'
}
</script>

<template>
  <section class="card stack settings" aria-label="Pengaturan tampilan dan cache">
    <div class="row">
      <button
        class="chip"
        type="button"
        :aria-pressed="prefs.darkMode"
        data-testid="toggle-dark"
        @click="toggleDark"
      >
        Mode gelap: {{ prefs.darkMode ? 'Aktif' : 'Nonaktif' }}
      </button>

      <div class="row">
        <button
          class="chip"
          type="button"
          aria-label="Perkecil ukuran huruf Arab"
          :disabled="prefs.arabicFontSize <= ARABIC_FONT_MIN"
          @click="decreaseFont"
        >
          A-
        </button>
        <span class="muted settings__font">Huruf Arab {{ prefs.arabicFontSize }}px</span>
        <button
          class="chip"
          type="button"
          aria-label="Perbesar ukuran huruf Arab"
          :disabled="prefs.arabicFontSize >= ARABIC_FONT_MAX"
          @click="increaseFont"
        >
          A+
        </button>
      </div>
    </div>

    <div class="row">
      <button
        class="chip"
        type="button"
        :disabled="content.syncing"
        data-testid="refresh-content"
        @click="content.refresh()"
      >
        {{ content.syncing ? 'Memeriksa…' : 'Periksa pembaruan konten' }}
      </button>
      <span v-if="content.quranVersion" class="muted">
        Al-Qur'an offline versi {{ content.quranVersion }}
      </span>
      <span v-else class="muted">Al-Qur'an belum tersimpan offline</span>
    </div>

    <p v-if="content.error" class="notice notice--error" role="alert">{{ content.error }}</p>

    <div>
      <template v-if="!confirming">
        <button class="chip" type="button" data-testid="clear-cache" @click="confirming = true">
          Hapus cache offline
        </button>
      </template>
      <div v-else class="stack">
        <p class="notice">
          Hapus salinan offline di perangkat? Data server (bookmark, preferensi, catatan
          Yaumiyah) tidak terhapus.
        </p>
        <div class="row">
          <button class="btn" type="button" data-testid="confirm-clear-cache" @click="clearCache">
            Ya, hapus cache
          </button>
          <button class="btn btn--secondary" type="button" @click="confirming = false">Batal</button>
        </div>
      </div>
      <p v-if="clearedMessage" class="notice" role="status">{{ clearedMessage }}</p>
    </div>
  </section>
</template>

<style scoped>
.settings__font {
  font-size: 0.875rem;
}
</style>
