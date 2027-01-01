<script setup lang="ts">
import type { QuranAyah } from '@/types/ibadah'

/**
 * Kartu satu ayat (Figma P5/P14): nomor bulat hijau lembut, teks Arab 16/600,
 * latin, terjemah, tafsir ringkas, chip aksi (Audio, Tafsir, Tandai).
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
  (event: 'tafsir'): void
}>()
</script>

<template>
  <article class="ayah" :data-ayah="`${ayah.surah}:${ayah.ayah}`">
    <header class="ayah__head">
      <span class="ayah__number">{{ ayah.ayah }}</span>
      <span v-if="ayah.juz" class="tiny ayah__meta">Juz {{ ayah.juz }}</span>
    </header>

    <p class="arabic ayah__arabic" lang="ar" dir="rtl">{{ ayah.arabic }}</p>

    <p v-if="showLatin && ayah.latin" class="ayah__latin">{{ ayah.latin }}</p>

    <p v-if="showTranslation && ayah.translation" class="ayah__translation">
      {{ ayah.translation }}
    </p>

    <div v-if="showTafsir && ayah.tafsir" class="ayah__tafsir">
      <p class="ayah__tafsir-title">Tafsir ringkas</p>
      <p class="ayah__tafsir-body">{{ ayah.tafsir }}</p>
    </div>

    <p v-if="showTajwid && ayah.tajwid" class="tiny ayah__meta">Tajwid: {{ ayah.tajwid }}</p>

    <div class="row ayah__actions">
      <button
        v-if="ayah.audio_url"
        class="chip chip--soft"
        type="button"
        @click="$emit('audio', ayah)"
      >
        {{ isPlaying ? '■ Hentikan' : '▶ Audio' }}
      </button>
      <button
        class="chip chip--soft"
        type="button"
        :aria-pressed="showTafsir"
        @click="$emit('tafsir')"
      >
        Tafsir
      </button>
      <button
        class="chip chip--soft"
        type="button"
        :aria-pressed="bookmarked"
        :disabled="bookmarkBusy"
        @click="$emit('bookmark', ayah)"
      >
        {{ bookmarkBusy ? 'Menyimpan…' : bookmarked ? 'Tersimpan' : 'Tandai' }}
      </button>
      <button class="chip chip--soft" type="button" @click="$emit('last-read', ayah)">
        Terakhir dibaca
      </button>
    </div>

    <p v-if="audioError" class="notice notice--error ayah__error" role="alert">
      {{ audioError }}
      <button class="chip chip--soft" type="button" @click="$emit('audio', ayah)">Coba lagi</button>
    </p>
  </article>
</template>

<style scoped>
.ayah {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 1rem;
  border: 1px solid var(--surface-card-border);
  border-radius: var(--radius-card);
  background: var(--surface-card);
}

.ayah + .ayah {
  margin-top: 0.75rem;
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
  width: 24px;
  height: 24px;
  border-radius: 50%;
  background: var(--accent-soft);
  color: var(--accent-primary);
  font-size: 11px;
  font-weight: 700;
}

.ayah__meta {
  color: var(--text-secondary);
}

.ayah__arabic {
  font-size: 16px;
  font-weight: 600;
  color: var(--text-primary);
}

.ayah__latin {
  margin: 0;
  font-size: 11px;
  font-weight: 500;
  font-style: italic;
  color: var(--text-secondary);
}

.ayah__translation {
  margin: 0;
  font-size: 12px;
  color: var(--text-body);
}

.ayah__tafsir {
  padding: 0.75rem;
  border-radius: var(--radius-field);
  background: var(--accent-soft);
  border: 1px solid var(--accent-soft-strong);
}

.ayah__tafsir-title {
  font-size: var(--font-size-small);
  font-weight: 700;
  color: var(--accent-primary-strong);
}

.ayah__tafsir-body {
  margin-top: 0.25rem;
  font-size: var(--font-size-body);
  color: var(--text-body);
}

.ayah__actions {
  margin-top: 0.25rem;
}

.ayah__error {
  margin: 0;
}
</style>
