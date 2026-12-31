<script setup lang="ts">
import type { QuranAyah } from '@/types/ibadah'

/**
 * Kartu satu ayat: teks Arab, terjemah, latin/tafsir opsional, audio, dan
 * aksi bookmark / terakhir dibaca.
 */
defineProps<{
  ayah: QuranAyah
  bookmarked: boolean
  bookmarkBusy: boolean
  showTranslation: boolean
  showLatin: boolean
  showTafsir: boolean
  showTajwid: boolean
  isPlaying: boolean
  audioError: string | null
}>()

defineEmits<{
  (event: 'bookmark', ayah: QuranAyah): void
  (event: 'last-read', ayah: QuranAyah): void
  (event: 'audio', ayah: QuranAyah): void
}>()
</script>

<template>
  <article class="ayah" :data-ayah="`${ayah.surah}:${ayah.ayah}`">
    <header class="ayah__head">
      <span class="ayah__number">{{ ayah.surah }}:{{ ayah.ayah }}</span>
      <span v-if="ayah.juz" class="muted ayah__meta">Juz {{ ayah.juz }}</span>
    </header>

    <p class="arabic" lang="ar" dir="rtl">{{ ayah.arabic }}</p>

    <p v-if="showLatin && ayah.latin" class="ayah__latin">{{ ayah.latin }}</p>

    <p v-if="showTranslation && ayah.translation" class="ayah__translation">
      {{ ayah.translation }}
    </p>

    <div v-if="showTafsir && ayah.tafsir" class="ayah__tafsir">
      <strong>Tafsir ringkas:</strong> {{ ayah.tafsir }}
    </div>

    <p v-if="showTajwid && ayah.tajwid" class="muted ayah__meta">Tajwid: {{ ayah.tajwid }}</p>

    <div class="row ayah__actions">
      <button
        class="chip"
        type="button"
        :aria-pressed="bookmarked"
        :disabled="bookmarkBusy"
        @click="$emit('bookmark', ayah)"
      >
        {{ bookmarkBusy ? 'Menyimpan…' : bookmarked ? 'Tersimpan' : 'Bookmark' }}
      </button>
      <button class="chip" type="button" @click="$emit('last-read', ayah)">
        Terakhir dibaca
      </button>
      <button v-if="ayah.audio_url" class="chip" type="button" @click="$emit('audio', ayah)">
        {{ isPlaying ? 'Hentikan audio' : 'Putar audio' }}
      </button>
    </div>

    <p v-if="audioError" class="ayah__error" role="alert">
      {{ audioError }}
      <button class="chip" type="button" @click="$emit('audio', ayah)">Coba lagi</button>
    </p>
  </article>
</template>

<style scoped>
.ayah {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 1.125rem 0;
  border-bottom: 1px solid var(--surface-field-border);
}

.ayah:last-child {
  border-bottom: 0;
}

.ayah__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.ayah__number {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 3rem;
  min-height: 26px;
  padding: 0 0.5rem;
  border-radius: var(--radius-pill);
  background: var(--surface-secondary-button);
  font-size: 0.75rem;
  font-weight: 600;
}

.ayah__meta {
  font-size: 0.8125rem;
}

.ayah__latin {
  margin: 0;
  font-style: italic;
  color: var(--text-secondary);
}

.ayah__translation {
  margin: 0;
}

.ayah__tafsir {
  padding: 0.75rem;
  border-radius: var(--radius-field);
  background: var(--surface-secondary-button);
  font-size: 0.9375rem;
}

.ayah__actions {
  margin-top: 0.25rem;
}

.ayah__error {
  margin: 0;
  color: var(--danger-text);
  font-size: 0.875rem;
}
</style>
