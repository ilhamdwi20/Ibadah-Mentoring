<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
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
  <section class="privacy page">
    <RouterLink class="back-pill" :to="{ name: 'akun' }">‹ Akun</RouterLink>

    <div>
      <h1>Pemberitahuan privasi</h1>
      <p class="page-head__sub">Baca, setujui, atau tarik persetujuan Anda.</p>
    </div>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="3" title="Memuat pemberitahuan privasi" />

    <StateBlock
      v-else-if="loadError"
      state="error"
      :message="loadError"
      action-label="Coba lagi"
      @action="loadNotice"
    />

    <template v-else-if="notice && notice.body">
      <div class="card stack--tight">
        <div class="row row--between row--nowrap">
          <p class="card__title">Versi {{ notice.version }}</p>
          <span class="chip chip--accent">Berlaku</span>
        </div>
        <p class="privacy__body">{{ notice.body }}</p>
      </div>

      <div class="card stack--tight">
        <p class="card__title">Persetujuan</p>

        <p v-if="auth.consents?.privacy" class="tiny">
          Anda sudah menyetujui pemberitahuan privasi ini.
        </p>
        <p v-else class="tiny">
          Menyetujui pemberitahuan ini menjadikan akun Anda peserta aktif pada kelompok
          yang ditunjuk pembina. Bila pemberitahuan berubah secara material, persetujuan
          ulang diperlukan sebelum data baru diisi.
        </p>

        <p v-if="auth.error" class="notice notice--error" role="alert">{{ auth.error }}</p>

        <div class="privacy__actions">
          <button
            v-if="!auth.consents?.privacy"
            class="btn btn--block"
            type="button"
            :disabled="busy"
            @click="grant"
          >
            {{ busy ? 'Menyimpan…' : 'Saya menyetujui' }}
          </button>

          <template v-else-if="!confirmingRevoke">
            <button
              class="btn btn--secondary btn--block"
              type="button"
              :disabled="busy"
              @click="confirmingRevoke = true"
            >
              Tarik persetujuan
            </button>
          </template>

          <template v-else>
            <button class="btn btn--block" type="button" :disabled="busy" @click="revoke">
              {{ busy ? 'Memproses…' : 'Ya, tarik persetujuan' }}
            </button>
            <button
              class="btn btn--secondary btn--block"
              type="button"
              :disabled="busy"
              @click="confirmingRevoke = false"
            >
              Batal
            </button>
          </template>
        </div>

        <p v-if="confirmingRevoke" class="notice notice--error" role="alert">
          Konfirmasi: menarik persetujuan akan menutup keanggotaan, menonaktifkan akun
          Anda, dan mengakhiri sesi ini.
        </p>

        <p class="notice notice--warning privacy__warning">
          Menarik persetujuan privasi menutup keanggotaan dan menonaktifkan akun. Pembina
          perlu mengaktifkan kembali akun Anda; setelah itu Anda diminta menyetujui
          pemberitahuan ini lagi sebelum menjadi peserta aktif.
        </p>
      </div>
    </template>

    <StateBlock
      v-else
      state="empty"
      message="Pemberitahuan privasi belum diterbitkan."
    />
  </section>
</template>

<style scoped>
.privacy__body {
  white-space: pre-wrap;
  margin: 0;
  font-size: var(--font-size-small);
  color: var(--text-body);
  line-height: 1.6;
}

.privacy__actions {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.privacy__warning {
  font-size: var(--font-size-tiny);
}
</style>
