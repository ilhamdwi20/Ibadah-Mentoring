<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useAuthStore } from '@/stores/auth'
import type { PrivacyNotice } from '@/types/api'

const auth = useAuthStore()
const notice = ref<PrivacyNotice | null>(null)
const loading = ref(true)

onMounted(async () => {
  try {
    notice.value = await auth.fetchPrivacyNotice()
  } finally {
    loading.value = false
  }
})

async function grant(): Promise<void> {
  await auth.grantConsent('privacy')
}

async function revoke(): Promise<void> {
  await auth.revokeConsent('privacy')
}
</script>

<template>
  <section class="privacy stack">
    <div class="card stack">
      <h1>Pemberitahuan privasi</h1>

      <p v-if="loading" class="muted">Memuat…</p>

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
        yang ditunjuk pembina.
      </p>

      <div class="privacy__actions">
        <button
          v-if="!auth.consents?.privacy"
          class="btn"
          type="button"
          @click="grant"
        >
          Saya menyetujui
        </button>

        <button
          v-else
          class="btn btn--secondary"
          type="button"
          @click="revoke"
        >
          Tarik persetujuan
        </button>
      </div>

      <p class="muted privacy__warning">
        Menarik persetujuan privasi menutup keanggotaan dan menonaktifkan akun. Untuk
        aktif kembali, Anda perlu menyetujui pemberitahuan ini lagi.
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
  color: #c0392b;
  font-size: 0.875rem;
}
</style>
