<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useYaumiyahStore } from '@/stores/yaumiyahScreen'
import { yaumiyahApi } from '@/api/yaumiyah'
import { ApiError } from '@/api/client'
import { formatDateShort } from '@/lib/dayLabel'

/**
 * P8 Akun (FR-PRV-02, FR-PRV-03, FR-YMY-05; BR-06, BR-20).
 *
 * - Kartu profil: avatar inisial, nama, username · kelompok.
 * - Kartu halangan (peserta perempuan + persetujuan halangan): tambah
 *   periode, akhiri halangan aktif, lihat riwayat.
 * - Kartu persetujuan: privasi, halangan, persentase tepat (FR-PRV-04).
 * - Menu: ganti password, privasi & persetujuan, permintaan data (segera
 *   hadir - endpoint P2 belum tersedia), tampilan & cache offline, keluar.
 */
const auth = useAuthStore()
const yaumiyah = useYaumiyahStore()
const router = useRouter()

const halangan = ref<Array<{ id: number; start_date: string; end_date: string | null }>>([])
const halanganLoading = ref(false)
const halanganError = ref<string | null>(null)
const halanganSaving = ref(false)
const startDate = ref('')
const endDate = ref('')
const showHalangan = ref(false)
const consentBusy = ref(false)
const consentMessage = ref<string | null>(null)

const initials = computed(() => {
  const name = auth.user?.name?.trim() ?? ''
  if (!name) return '?'
  const parts = name.split(/\s+/).slice(0, 2)
  return parts.map((p) => p.charAt(0).toUpperCase()).join('')
})

const roleLabel = computed(() => {
  if (auth.isSuperAdmin) return 'Super admin'
  if (auth.isAdmin) return 'Pembina'
  return 'Peserta'
})

const canHalangan = computed(() => auth.user?.gender === 'P' && auth.consents?.halangan === true)

const activeHalangan = computed(() =>
  halangan.value.find((p) => p.end_date === null || p.end_date >= yaumiyah.today) ?? null,
)

const sortedHalangan = computed(() =>
  [...halangan.value].sort((a, b) => (a.start_date < b.start_date ? 1 : -1)),
)

const yaumiyahToday = computed(() => yaumiyah.today)

async function loadHalangan(): Promise<void> {
  if (!canHalangan.value) return
  halanganLoading.value = true
  halanganError.value = null
  try {
    const response = await yaumiyahApi.halanganList()
    halangan.value = response.data
  } catch (caught) {
    halanganError.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat halangan.'
  } finally {
    halanganLoading.value = false
  }
}

async function addHalangan(): Promise<void> {
  if (!startDate.value) {
    halanganError.value = 'Tanggal mulai wajib diisi.'
    return
  }
  halanganSaving.value = true
  halanganError.value = null
  try {
    await yaumiyahApi.createHalangan({
      start_date: startDate.value,
      end_date: endDate.value || null,
    })
    startDate.value = ''
    endDate.value = ''
    showHalangan.value = false
    await loadHalangan()
  } catch (caught) {
    halanganError.value = caught instanceof ApiError ? caught.message : 'Gagal menyimpan halangan.'
  } finally {
    halanganSaving.value = false
  }
}

async function endHalangan(id: number, start: string): Promise<void> {
  halanganSaving.value = true
  halanganError.value = null
  try {
    const yesterday = addDays(start, -1)
    await yaumiyahApi.updateHalangan(id, { end_date: yesterday < start ? null : yesterday })
    await loadHalangan()
  } catch (caught) {
    halanganError.value = caught instanceof ApiError ? caught.message : 'Gagal mengakhiri halangan.'
  } finally {
    halanganSaving.value = false
  }
}

function addDays(date: string, days: number): string {
  const [y, m, d] = date.split('-').map(Number)
  const dt = new Date(Date.UTC(y, (m ?? 1) - 1, d ?? 1))
  dt.setUTCDate(dt.getUTCDate() + days)
  const pad = (n: number): string => String(n).padStart(2, '0')
  return `${dt.getUTCFullYear()}-${pad(dt.getUTCMonth() + 1)}-${pad(dt.getUTCDate())}`
}

async function toggleConsent(type: 'halangan' | 'exact_percentage'): Promise<void> {
  if (consentBusy.value) return
  consentBusy.value = true
  consentMessage.value = null
  try {
    if (auth.consents?.[type]) {
      await auth.revokeConsent(type)
      consentMessage.value = 'Persetujuan dicabut.'
    } else {
      await auth.grantConsent(type)
      consentMessage.value = 'Persetujuan disimpan.'
    }
    await loadHalangan()
  } finally {
    consentBusy.value = false
  }
}

async function logout(): Promise<void> {
  await auth.logout()
  await router.push({ name: 'login' })
}

onMounted(async () => {
  yaumiyah.refreshToday()
  await loadHalangan()
})
</script>

<template>
  <section class="page akun">
    <div>
      <h1>Akun</h1>
      <p class="page-head__sub">Kelola profil dan privasi Anda</p>
    </div>

    <!-- Kartu profil -->
    <div class="card akun__profile row row--between row--nowrap">
      <div class="row row--nowrap">
        <span class="avatar avatar--lg">{{ initials }}</span>
        <div>
          <p class="card__title">{{ auth.user?.name ?? 'Pengguna' }}</p>
          <p class="tiny">
            {{ auth.user?.username }} · {{ roleLabel }}
          </p>
        </div>
      </div>
      <RouterLink class="akun__chevron" :to="{ name: 'akun-settings' }" aria-label="Pengaturan akun">
        ›
      </RouterLink>
    </div>

    <!-- Kartu halangan -->
    <div v-if="canHalangan" class="card stack--tight">
      <div class="row row--nowrap">
        <span class="akun__icon" aria-hidden="true">☾</span>
        <div>
          <p class="card__title">Halangan (peserta perempuan)</p>
          <p class="tiny">Hanya terlihat oleh Anda dan pembina.</p>
        </div>
      </div>

      <div v-if="activeHalangan" class="card card--warning row row--between">
        <div>
          <p class="card__title">Mode halangan aktif</p>
          <p class="tiny">Sejak {{ formatDateShort(activeHalangan.start_date) }}</p>
        </div>
        <button
          type="button"
          class="btn btn--sm"
          :disabled="halanganSaving"
          @click="endHalangan(activeHalangan.id, activeHalangan.start_date)"
        >
          Akhiri halangan
        </button>
      </div>

      <p v-if="halanganError" class="notice notice--error" role="alert">{{ halanganError }}</p>

      <div v-if="showHalangan" class="stack--tight">
        <label class="label" for="akun-halangan-start">Tanggal mulai</label>
        <input
          id="akun-halangan-start"
          v-model="startDate"
          class="field"
          type="date"
          :max="yaumiyahToday"
        />
        <label class="label" for="akun-halangan-end">Tanggal selesai (kosongkan bila belum tahu)</label>
        <input
          id="akun-halangan-end"
          v-model="endDate"
          class="field"
          type="date"
          :min="startDate"
          :max="yaumiyahToday"
        />
        <button
          type="button"
          class="btn btn--sm btn--block"
          :disabled="halanganSaving"
          @click="addHalangan"
        >
          Simpan halangan
        </button>
      </div>

      <button
        v-else
        type="button"
        class="btn btn--sm btn--secondary btn--block"
        @click="showHalangan = true"
      >
        Tambah periode halangan
      </button>

      <div v-if="halanganLoading" class="tiny">Memuat halangan…</div>
      <ul v-else-if="sortedHalangan.length > 0" class="akun__list">
        <li v-for="period in sortedHalangan" :key="period.id" class="akun__list-item">
          <span class="tiny">
            {{ formatDateShort(period.start_date) }} –
            {{ period.end_date ? formatDateShort(period.end_date) : 'sekarang' }}
          </span>
        </li>
      </ul>
    </div>

    <!-- Persetujuan -->
    <div class="card stack--tight">
      <p class="card__title">Persetujuan</p>
      <p class="tiny">Privasi, halangan, dan persentase tepat.</p>
      <p v-if="consentMessage" class="notice" role="status">{{ consentMessage }}</p>

      <div class="list-row akun__consent-row">
        <div>
          <p class="card__title">Persetujuan privasi</p>
          <p class="tiny">{{ auth.consents?.privacy ? 'Sudah disetujui' : 'Belum disetujui' }}</p>
        </div>
        <RouterLink class="btn btn--sm btn--secondary" :to="{ name: 'privacy' }">
          Kelola
        </RouterLink>
      </div>

      <div class="list-row akun__consent-row">
        <div>
          <p class="card__title">Pembina boleh melihat persentase tepat</p>
          <p class="tiny">Jika tidak, pembina hanya melihat kategori.</p>
        </div>
        <button
          type="button"
          class="akun__switch"
          :class="{ 'akun__switch--on': auth.consents?.exact_percentage }"
          role="switch"
          :aria-checked="auth.consents?.exact_percentage === true"
          aria-label="Persetujuan persentase tepat"
          :disabled="consentBusy"
          @click="toggleConsent('exact_percentage')"
        >
          <span class="akun__switch-knob" />
        </button>
      </div>
    </div>

    <!-- Menu -->
    <div class="card card--flat akun__menu">
      <RouterLink class="list-row list-row--interactive" :to="{ name: 'change-password' }">
        <span class="card__title">Ganti password</span>
        <span class="akun__chevron">›</span>
      </RouterLink>
      <RouterLink class="list-row list-row--interactive" :to="{ name: 'privacy' }">
        <span class="card__title">Privasi dan persetujuan</span>
        <span class="akun__chevron">›</span>
      </RouterLink>
      <RouterLink class="list-row list-row--interactive" :to="{ name: 'akun-settings' }">
        <span class="card__title">Tampilan dan cache offline</span>
        <span class="akun__chevron">›</span>
      </RouterLink>
      <div class="list-row">
        <span class="card__title">Ajukan permintaan data</span>
        <span class="chip chip--soft">Segera hadir</span>
      </div>
      <button type="button" class="list-row list-row--interactive" @click="logout">
        <span class="card__title akun__logout">Keluar</span>
      </button>
    </div>

    <p class="tiny akun__version">Versi 1.1 · data tersimpan aman di perangkat</p>
  </section>
</template>

<style scoped>
.akun__profile {
  gap: 0.75rem;
}

.akun__chevron {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  /* WCAG 2.2 2.5.8: target sentuh minimal 24x24 px. */
  min-width: 24px;
  min-height: 24px;
  color: var(--text-tertiary);
  font-size: 20px;
  font-weight: 500;
  line-height: 1;
}

.akun__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: var(--accent-soft);
  color: var(--accent-on-dark);
  font-size: 16px;
  flex: 0 0 auto;
}

.akun__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.akun__list-item {
  padding: 0.5rem 0.625rem;
  border-radius: 10px;
  background: var(--surface-muted);
}

.akun__consent-row {
  padding: 0.5rem 0;
}

.akun__menu {
  padding: 0;
}

.akun__logout {
  color: var(--danger-text);
  font-weight: 600;
}

.akun__switch {
  position: relative;
  /* Rail 38x22 px, tetapi target sentuh tetap 24 px minimum (WCAG 2.2 2.5.8). */
  width: 38px;
  min-width: 38px;
  min-height: 24px;
  height: 22px;
  border: 0;
  border-radius: 11px;
  background: var(--neutral-chip-bg);
  padding: 0;
  flex: 0 0 auto;
}

.akun__switch::before {
  content: '';
  position: absolute;
  inset: -1px 0;
}

.akun__switch--on {
  background: var(--accent-primary);
}

.akun__switch-knob {
  position: absolute;
  top: 2px;
  left: 2px;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: #ffffff;
  transition: transform 0.15s ease;
}

.akun__switch--on .akun__switch-knob {
  transform: translateX(16px);
}

.akun__version {
  text-align: center;
}
</style>
