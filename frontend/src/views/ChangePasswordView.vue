<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import type { PrivacyNotice } from '@/types/api'

/**
 * P1 Aktivasi akun / Ganti password (FR-AUTH-03, FR-AUTH-07, FR-PRV-01; BR-20).
 *
 * - Password sementara hanya berlaku sekali; selama must_change_password
 *   aktif semua rute lain dialihkan ke layar ini.
 * - Password baru minimal 8 karakter dan harus diulang.
 * - Kartu pemberitahuan privasi + checkbox persetujuan: akun belum menjadi
 *   peserta aktif sebelum privasi disetujui (server menegakkannya lewat
 *   filter privacyconsent).
 * - "Sudah aktivasi? Masuk di sini." mengarah ke layar masuk.
 */
const auth = useAuthStore()
const router = useRouter()

const currentPassword = ref('')
const newPassword = ref('')
const confirmPassword = ref('')
const showPassword = ref(false)
const localError = ref<string | null>(null)
const submitting = ref(false)

const notice = ref<PrivacyNotice | null>(null)
const noticeLoading = ref(true)
const noticeError = ref<string | null>(null)
const agreed = ref(false)
const consentBusy = ref(false)

const hasCurrent = computed(() => currentPassword.value.length > 0)
const alreadyConsented = computed(() => auth.consents?.privacy === true)

async function loadNotice(): Promise<void> {
  noticeLoading.value = true
  noticeError.value = null
  try {
    notice.value = await auth.fetchPrivacyNotice()
    agreed.value = auth.consents?.privacy === true
  } catch (caught) {
    noticeError.value =
      caught instanceof Error ? caught.message : 'Tidak dapat memuat pemberitahuan privasi.'
  } finally {
    noticeLoading.value = false
  }
}

async function submit(): Promise<void> {
  localError.value = null

  if (newPassword.value.length < 8) {
    localError.value = 'Password baru minimal 8 karakter.'
    return
  }

  if (newPassword.value !== confirmPassword.value) {
    localError.value = 'Konfirmasi password tidak sama.'
    return
  }

  submitting.value = true
  const ok = await auth.changePassword(currentPassword.value, newPassword.value)
  submitting.value = false

  if (ok) {
    await router.push({ name: 'login' })
  }
}

async function saveConsent(): Promise<void> {
  if (!agreed.value) {
    localError.value = 'Centang persetujuan privasi untuk melanjutkan.'
    return
  }
  consentBusy.value = true
  localError.value = null
  try {
    const ok = await auth.grantConsent('privacy')
    if (!ok) localError.value = auth.error ?? 'Tidak dapat menyimpan persetujuan.'
  } finally {
    consentBusy.value = false
  }
}

onMounted(() => {
  void loadNotice()
})
</script>

<template>
  <section class="page change">
    <div>
      <h1>Aktivasi akun</h1>
      <p class="page-head__sub">
        Akun dibuat oleh admin. Tidak ada pendaftaran mandiri.
      </p>
    </div>

    <div class="card stack">
      <form class="stack" @submit.prevent="submit">
        <div class="field-group">
          <label class="label" for="current">Password sementara</label>
          <div class="change__pw">
            <input
              id="current"
              v-model="currentPassword"
              class="field change__pw-input"
              type="password"
              autocomplete="current-password"
              placeholder="Masukkan password sementara"
              required
            />
            <button
              type="button"
              class="change__pw-toggle"
              aria-label="Tampilkan password"
              @click="showPassword = !showPassword"
            >
              {{ showPassword ? 'Sembunyikan' : 'Lihat' }}
            </button>
          </div>
        </div>

        <div class="field-group">
          <label class="label" for="new">Password baru</label>
          <input
            id="new"
            v-model="newPassword"
            class="field"
            type="password"
            autocomplete="new-password"
            minlength="8"
            placeholder="Minimal 8 karakter"
            required
          />
          <p class="tiny">Minimal 8 karakter.</p>
        </div>

        <div class="field-group">
          <label class="label" for="confirm">Ulangi password baru</label>
          <input
            id="confirm"
            v-model="confirmPassword"
            class="field"
            type="password"
            autocomplete="new-password"
            minlength="8"
            placeholder="Ketik ulang password baru"
            required
          />
        </div>

        <button class="btn btn--block" type="submit" :disabled="submitting || !hasCurrent">
          {{ submitting ? 'Menyimpan…' : 'Simpan password' }}
        </button>
      </form>
    </div>

    <!-- Kartu pemberitahuan privasi -->
    <div class="card card--soft stack--tight">
      <p class="card__title">Pemberitahuan privasi</p>

      <p v-if="noticeLoading" class="tiny">Memuat pemberitahuan privasi…</p>
      <p v-else-if="noticeError" class="notice notice--error" role="alert">{{ noticeError }}</p>
      <template v-else>
        <p class="tiny">
          {{
            notice?.body
              ? notice.body.slice(0, 400)
              : 'Data yang disimpan: identitas, kehadiran, yaumiyah, dan catatan mentoring.'
          }}
        </p>
        <p class="tiny">
          Penanggung jawab: pembina kelompok. Lama simpan: selama keanggotaan aktif.
          Hak peserta: akses, koreksi, dan pencabutan.
        </p>
        <p v-if="notice?.version" class="tiny">Versi: {{ notice.version }}</p>
      </template>
    </div>

    <!-- Checkbox persetujuan privasi -->
    <label class="change__check">
      <input
        id="agree-privacy"
        v-model="agreed"
        type="checkbox"
        class="change__checkbox"
        :disabled="alreadyConsented"
      />
      <span>
        Saya sudah membaca dan menyetujui pemberitahuan privasi.
        <template v-if="alreadyConsented"> (Sudah disetujui)</template>
      </span>
    </label>
    <RouterLink class="tiny change__link" :to="{ name: 'privacy' }">
      Baca pemberitahuan lengkap →
    </RouterLink>

    <p v-if="localError || auth.error" class="notice notice--error" role="alert">
      {{ localError || auth.error }}
    </p>

    <button
      type="button"
      class="btn btn--block"
      :disabled="consentBusy || alreadyConsented || !agreed"
      @click="saveConsent"
    >
      {{ alreadyConsented ? 'Persetujuan tersimpan' : consentBusy ? 'Menyimpan…' : 'Simpan dan lanjutkan' }}
    </button>

    <RouterLink class="change__login-link" :to="{ name: 'login' }">
      Sudah aktivasi? Masuk di sini.
    </RouterLink>
  </section>
</template>

<style scoped>
.change {
  padding-top: 1.5rem;
}

.change__pw {
  position: relative;
}

.change__pw-input {
  padding-right: 5.5rem;
}

.change__pw-toggle {
  position: absolute;
  top: 50%;
  right: 0.875rem;
  transform: translateY(-50%);
  border: 0;
  background: none;
  padding: 0;
  font-size: 12px;
  font-weight: 600;
  color: var(--accent-link);
}

.change__check {
  display: flex;
  align-items: flex-start;
  gap: 0.75rem;
  font-size: var(--font-size-body);
  font-weight: 500;
  color: var(--text-primary);
}

.change__checkbox {
  width: 22px;
  height: 22px;
  border-radius: 7px;
  accent-color: var(--accent-primary);
  flex: 0 0 auto;
  margin-top: 0.0625rem;
}

.change__link {
  color: var(--accent-link);
  font-weight: 600;
}

.change__login-link {
  text-align: center;
  font-size: 12px;
  font-weight: 500;
  color: var(--accent-link);
}
</style>
