<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import type { PrivacyNotice } from '@/types/api'

const auth = useAuthStore()
const router = useRouter()
const notice = ref<PrivacyNotice | null>(null)
const loading = ref(true)
const loadError = ref<string | null>(null)
const busy = ref(false)
const confirmingRevoke = ref(false)

async function loadNotice(): Promise<void> {
  loading.value = true
  loadError.value = null

  try {
    notice.value = await auth.fetchPrivacyNotice()
  } catch (caught) {
    notice.value = null
    loadError.value =
      caught instanceof Error
        ? caught.message
        : 'Tidak dapat memuat pemberitahuan privasi. Periksa koneksi lalu coba lagi.'
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  // Pemberitahuan material baru membuat persetujuan lama basi; muat ulang
  // /me agar tombol persetujuan mengikuti status server terbaru.
  void auth.fetchMe().catch(() => undefined)
  void loadNotice()
})

async function grant(): Promise<void> {
  if (busy.value) return

  busy.value = true

  try {
    await auth.grantConsent('privacy')
  } finally {
    busy.value = false
  }
}

async function revoke(): Promise<void> {
  if (busy.value) return

  busy.value = true

  try {
    const ok = await auth.revokeConsent('privacy')

    if (ok) {
      confirmingRevoke.value = false
      await router.replace({ name: 'login' })
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="privacy stack">
    <div class="card stack">
      <h1>Pemberitahuan privasi</h1>

      <p v-if="loading" class="muted">Memuat…</p>

      <template v-else-if="loadError">
        <p class="privacy__error" role="alert">{{ loadError }}</p>
        <div class="row">
          <button class="chip" type="button" @click="loadNotice">Coba lagi</button>
        </div>
      </template>

      <template v-else-if="notice && notice.body">
        <p class="muted">Versi {{ notice.version }}</p>
        <p class="privacy__body">{{ notice.body }}</p>
      </template>

      <p v-else class="muted">Pemberitahuan privasi belum diterbitkan.</p>

      <p v-if="auth.error" class="privacy__error" role="alert">{{ auth.error }}</p>
    </div>

    <div v-if="notice && notice.body" class="card stack">
      <h2>Persetujuan</h2>

      <p v-if="auth.consents?.privacy" class="muted">
        Anda sudah menyetujui pemberitahuan privasi ini.
      </p>
      <p v-else class="muted">
        Menyetujui pemberitahuan ini menjadikan akun Anda peserta aktif pada kelompok
        yang ditunjuk pembina. Bila pemberitahuan berubah secara material, persetujuan
        ulang diperlukan sebelum data baru diisi.
      </p>

      <div class="privacy__actions">
        <button
          v-if="!auth.consents?.privacy"
          class="btn"
          type="button"
          :disabled="busy"
          @click="grant"
        >
          {{ busy ? 'Menyimpan…' : 'Saya menyetujui' }}
        </button>

        <template v-else-if="!confirmingRevoke">
          <button
            class="btn btn--secondary"
            type="button"
            :disabled="busy"
            @click="confirmingRevoke = true"
          >
            Tarik persetujuan
          </button>
        </template>

        <template v-else>
          <button
            class="btn"
            type="button"
            :disabled="busy"
            @click="revoke"
          >
            {{ busy ? 'Memproses…' : 'Ya, tarik persetujuan' }}
          </button>
          <button
            class="btn btn--secondary"
            type="button"
            :disabled="busy"
            @click="confirmingRevoke = false"
          >
            Batal
          </button>
        </template>
      </div>

      <p v-if="confirmingRevoke" class="privacy__error" role="alert">
        Konfirmasi: menarik persetujuan akan menutup keanggotaan, menonaktifkan akun
        Anda, dan mengakhiri sesi ini.
      </p>

      <p class="muted privacy__warning">
        Menarik persetujuan privasi menutup keanggotaan dan menonaktifkan akun. Pembina
        perlu mengaktifkan kembali akun Anda; setelah itu Anda diminta menyetujui
        pemberitahuan ini lagi sebelum menjadi peserta aktif.
      </p>
    </div>
  </section>
</template>

<style scoped>
.privacy__body {
  white-space: pre-wrap;
  margin: 0;
}

.privacy__actions {
  display: flex;
  gap: 0.75rem;
  flex-wrap: wrap;
}

.privacy__warning {
  font-size: 0.8125rem;
  margin: 0;
}

.privacy__error {
  margin: 0;
  color: var(--danger-text);
  font-size: 0.875rem;
}
</style>
