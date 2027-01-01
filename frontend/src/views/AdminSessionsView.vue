<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { api, ApiError } from '@/api/client'
import { formatClock, formatDateShort } from '@/lib/dayLabel'
import type { GroupSummary, MentoringSession, QrPayload } from '@/types/fase5'

/**
 * M1 Sesi mentoring (FR-MNT-01, FR-MNT-02, FR-MNT-14; BR-03, BR-08).
 *
 * - Daftar sesi kelompok yang dibina (`GET /mentoring/sessions`).
 * - Sesi yang sedang dibuka menampilkan kartu QR (payload + countdown 5
 *   detik) dan tombol menuju kehadiran.
 * - Aksi cepat: buat sesi (M4), catat kehadiran manual (M2), pemateri &
 *   notulensi (M5), tutup sesi (finalize), batalkan sesi.
 * - Status fase dihitung server (SessionPhase) dan ditampilkan apa adanya.
 */
const sessions = ref<MentoringSession[]>([])
const groups = ref<GroupSummary[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const actionError = ref<string | null>(null)
const actionMessage = ref<string | null>(null)
const busy = ref(false)

const selectedGroupId = ref<number | null>(null)

const qr = ref<QrPayload | null>(null)
const qrLoading = ref(false)
const qrError = ref<string | null>(null)
const qrSeconds = ref(0)
const qrSessionId = ref<number | null>(null)

const showCreate = ref(false)
const createTitle = ref('Mentoring Pekanan')
const createDate = ref('')
const createStart = ref('19:30')
const createEnd = ref('21:00')
const createError = ref<string | null>(null)

let qrTimer: number | null = null

const visibleSessions = computed(() =>
  sessions.value.filter((s) => selectedGroupId.value === null || s.group_id === selectedGroupId.value),
)

const openSession = computed(
  () => visibleSessions.value.find((s) => s.phase === 'open' || s.phase === 'grace') ?? null,
)

const upcoming = computed(() =>
  visibleSessions.value.filter((s) => s.phase === 'scheduled' || s.phase === 'upcoming'),
)

const past = computed(() =>
  visibleSessions.value.filter(
    (s) => s.status === 'closed' || s.phase === 'ended' || s.phase === 'finalized' || s.phase === 'closed',
  ),
)

const cancelled = computed(() => visibleSessions.value.filter((s) => s.status === 'cancelled'))

const phaseLabel = (session: MentoringSession): string => {
  if (session.status === 'cancelled') return 'Dibatalkan'
  switch (session.phase) {
    case 'open':
      return 'Dibuka'
    case 'grace':
      return 'Masa tenggang'
    case 'ended':
    case 'closed':
      return 'Tertutup'
    case 'finalized':
      return 'Final'
    default:
      return 'Mendatang'
  }
}

const phaseChipClass = (session: MentoringSession): string => {
  if (session.status === 'cancelled') return 'chip--danger'
  if (session.phase === 'open' || session.phase === 'grace') return 'chip--accent'
  if (session.phase === 'ended' || session.phase === 'closed' || session.phase === 'finalized') return 'chip--soft'
  return 'chip--soft'
}

const qrProgress = computed(() => {
  if (!qr.value || qr.value.seconds_left <= 0) return 0
  const ratio = qrSeconds.value / qr.value.seconds_left
  return Math.max(0, Math.min(100, Math.round(ratio * 100)))
})

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const [sessionResult, groupResult] = await Promise.all([
      api.get<MentoringSession[]>('/mentoring/sessions', { per_page: 100 }),
      api.get<GroupSummary[]>('/admin/my-groups'),
    ])
    sessions.value = Array.isArray(sessionResult.data) ? sessionResult.data : []
    groups.value = Array.isArray(groupResult.data) ? groupResult.data : []
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat sesi.'
  } finally {
    loading.value = false
  }
}

async function loadQr(sessionId: number): Promise<void> {
  qrLoading.value = true
  qrError.value = null
  qrSessionId.value = sessionId
  try {
    const response = await api.get<QrPayload>(`/mentoring/sessions/${sessionId}/qr`)
    qr.value = response.data
    qrSeconds.value = response.data.seconds_left
    startQrTimer(sessionId)
  } catch (caught) {
    qr.value = null
    qrError.value =
      caught instanceof ApiError ? caught.message : 'QR belum tersedia untuk sesi ini.'
  } finally {
    qrLoading.value = false
  }
}

function startQrTimer(sessionId: number): void {
  stopQrTimer()
  qrTimer = window.setInterval(() => {
    if (qrSeconds.value > 0) {
      qrSeconds.value -= 1
      return
    }
    void loadQr(sessionId)
  }, 1000)
}

function stopQrTimer(): void {
  if (qrTimer !== null) {
    window.clearInterval(qrTimer)
    qrTimer = null
  }
}

async function finalize(session: MentoringSession): Promise<void> {
  const count = window.prompt('Jumlah hadir fisik (headcount) sebelum menutup sesi:', '0')
  if (count === null) return
  const headcount = Number(count)
  if (!Number.isInteger(headcount) || headcount < 0) {
    actionError.value = 'Headcount harus bilangan bulat 0 atau lebih.'
    return
  }
  busy.value = true
  actionError.value = null
  actionMessage.value = null
  try {
    await api.post(`/mentoring/sessions/${session.id}/headcount`, { headcount })
    await api.post(`/mentoring/sessions/${session.id}/finalize`)
    actionMessage.value = 'Sesi ditutup dan laporan Final disiapkan.'
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal menutup sesi.'
  } finally {
    busy.value = false
  }
}

async function cancel(session: MentoringSession): Promise<void> {
  const reason = window.prompt('Alasan pembatalan sesi (wajib):', '')
  if (reason === null) return
  if (reason.trim() === '') {
    actionError.value = 'Alasan pembatalan wajib diisi.'
    return
  }
  busy.value = true
  actionError.value = null
  actionMessage.value = null
  try {
    await api.post(`/mentoring/sessions/${session.id}/cancel`, { reason: reason.trim() })
    actionMessage.value = 'Sesi dibatalkan.'
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal membatalkan sesi.'
  } finally {
    busy.value = false
  }
}

async function createSession(): Promise<void> {
  if (!selectedGroupId.value) {
    createError.value = 'Pilih kelompok terlebih dahulu.'
    return
  }
  if (!createDate.value) {
    createError.value = 'Tanggal wajib diisi.'
    return
  }
  busy.value = true
  createError.value = null
  try {
    await api.post('/mentoring/sessions', {
      group_id: selectedGroupId.value,
      title: createTitle.value.trim(),
      planned_date: createDate.value,
      start_at: `${createDate.value} ${createStart.value}:00`,
      end_at: `${createDate.value} ${createEnd.value}:00`,
    })
    showCreate.value = false
    actionMessage.value = 'Sesi dibuat.'
    await load()
  } catch (caught) {
    createError.value = caught instanceof ApiError ? caught.message : 'Gagal membuat sesi.'
  } finally {
    busy.value = false
  }
}

function pickGroup(): void {
  selectedGroupId.value = groups.value[0]?.id ?? null
}

onMounted(async () => {
  await load()
  pickGroup()
})

onBeforeUnmount(stopQrTimer)
</script>

<template>
  <section class="page admin-sessions">
    <div class="page-head">
      <div>
        <h1>Sesi mentoring</h1>
        <p class="page-head__sub">
          {{ groups.length > 0 ? `${groups[0]?.name ?? 'Kelompok'}` : 'Belum ada kelompok yang dibina' }}
        </p>
      </div>
      <span v-if="openSession" class="chip chip--accent">{{ phaseLabel(openSession) }}</span>
    </div>

    <div class="row row--between">
      <select
        v-if="groups.length > 1"
        v-model="selectedGroupId"
        class="field admin-sessions__select"
        aria-label="Pilih kelompok"
      >
        <option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option>
      </select>
      <RouterLink class="btn btn--secondary btn--sm" :to="{ name: 'admin-participants' }">
        Peserta
      </RouterLink>
      <RouterLink class="btn btn--secondary btn--sm" :to="{ name: 'admin-reports' }">
        Laporan
      </RouterLink>
    </div>

    <p v-if="actionError" class="notice notice--error" role="alert">{{ actionError }}</p>
    <p v-if="actionMessage" class="notice" role="status">{{ actionMessage }}</p>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="4" title="Memuat sesi" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <template v-else>
      <!-- Sesi dibuka + QR -->
      <div v-if="openSession" class="card stack--tight">
        <div class="row row--between row--nowrap">
          <div>
            <p class="card__title">{{ openSession.title }}</p>
            <p class="tiny">
              {{ formatDateShort(openSession.planned_date) }} · {{ formatClock(openSession.start_at) }}
            </p>
          </div>
          <span class="chip" :class="phaseChipClass(openSession)">{{ phaseLabel(openSession) }}</span>
        </div>

        <div class="admin-sessions__qr-wrap">
          <p class="tiny admin-sessions__qr-title">
            <span class="admin-sessions__dot" aria-hidden="true" />
            QR aktif · berganti setiap 5 detik
          </p>

          <div v-if="qrLoading" class="admin-sessions__qr-placeholder">
            <StateBlock state="loading" :skeleton-rows="1" title="Memuat QR" />
          </div>

          <StateBlock
            v-else-if="qrError"
            state="error"
            :message="qrError"
            action-label="Coba lagi"
            @action="loadQr(openSession.id)"
          />

          <template v-else-if="qr && qrSessionId === openSession.id">
            <div class="admin-sessions__qr" role="img" :aria-label="`QR sesi ${openSession.title}`">
              <code class="admin-sessions__qr-code">{{ qr.payload }}</code>
            </div>
            <div class="progress" role="progressbar" :aria-valuenow="qrProgress" aria-valuemin="0" aria-valuemax="100">
              <div class="progress__value" :style="{ width: `${qrProgress}%` }" />
            </div>
            <p class="tiny">
              QR berganti setiap 5 detik · layar tetap menyala · sisa {{ qrSeconds }} detik
            </p>
          </template>

          <button v-else type="button" class="btn btn--sm" @click="loadQr(openSession.id)">
            Tampilkan QR
          </button>
        </div>

        <RouterLink
          class="btn btn--block"
          :to="{ name: 'admin-attendance', params: { id: openSession.id } }"
        >
          Catat kehadiran manual
        </RouterLink>
        <RouterLink
          class="btn btn--soft btn--block"
          :to="{ name: 'admin-attendance', params: { id: openSession.id }, query: { tab: 'notes' } }"
        >
          Pemateri dan notulensi
        </RouterLink>
        <button
          type="button"
          class="btn btn--secondary btn--block admin-sessions__danger"
          :disabled="busy"
          @click="finalize(openSession)"
        >
          Tutup sesi · konfirmasi jumlah hadir
        </button>
        <button type="button" class="btn btn--ghost btn--block" :disabled="busy" @click="cancel(openSession)">
          Batalkan sesi
        </button>
      </div>

      <p v-else class="notice">
        Tidak ada sesi yang sedang dibuka. Sesi dibuka otomatis pada jam mulai (BR-03).
      </p>

      <!-- Buat sesi -->
      <button type="button" class="btn btn--block" @click="showCreate = !showCreate">
        {{ showCreate ? 'Tutup form' : '+ Buat sesi' }}
      </button>

      <div v-if="showCreate" class="card stack--tight">
        <p class="card__title">Buat sesi</p>
        <label class="label" for="sesi-group">Kelompok</label>
        <select id="sesi-group" v-model="selectedGroupId" class="field">
          <option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option>
        </select>

        <label class="label" for="sesi-title">Judul sesi</label>
        <input id="sesi-title" v-model="createTitle" class="field" type="text" maxlength="200" />

        <label class="label" for="sesi-date">Tanggal</label>
        <input id="sesi-date" v-model="createDate" class="field" type="date" />

        <div class="row">
          <div class="admin-sessions__time">
            <label class="label" for="sesi-start">Jam mulai</label>
            <input id="sesi-start" v-model="createStart" class="field" type="time" />
          </div>
          <div class="admin-sessions__time">
            <label class="label" for="sesi-end">Jam selesai</label>
            <input id="sesi-end" v-model="createEnd" class="field" type="time" />
          </div>
        </div>

        <p v-if="createError" class="notice notice--error" role="alert">{{ createError }}</p>
        <button type="button" class="btn btn--block" :disabled="busy" @click="createSession">
          Simpan sesi
        </button>
      </div>

      <!-- Sesi mendatang -->
      <h2 class="section-label">Sesi mendatang</h2>
      <StateBlock v-if="upcoming.length === 0" state="empty" message="Belum ada sesi mendatang." />
      <div v-else class="card card--flat">
        <div v-for="session in upcoming" :key="session.id" class="list-row">
          <div>
            <p class="card__title">{{ session.title }}</p>
            <p class="tiny">
              {{ formatDateShort(session.planned_date) }} · {{ formatClock(session.start_at) }} –
              {{ formatClock(session.end_at) }}
            </p>
          </div>
          <RouterLink
            class="btn btn--sm btn--secondary"
            :to="{ name: 'admin-attendance', params: { id: session.id } }"
          >
            Detail
          </RouterLink>
        </div>
      </div>

      <!-- Sesi lampau -->
      <h2 class="section-label">Sesi lampau</h2>
      <StateBlock v-if="past.length === 0 && cancelled.length === 0" state="empty" message="Belum ada sesi lampau." />
      <div v-else class="card card--flat">
        <div v-for="session in [...past, ...cancelled]" :key="session.id" class="list-row">
          <div>
            <p class="card__title">{{ session.title }}</p>
            <p class="tiny">
              {{ formatDateShort(session.planned_date) }} · {{ formatClock(session.start_at) }}
            </p>
          </div>
          <span class="chip" :class="phaseChipClass(session)">{{ phaseLabel(session) }}</span>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.admin-sessions__select {
  max-width: 12rem;
}

.admin-sessions__qr-wrap {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.5rem;
  padding: 0.75rem 0 0.25rem;
}

.admin-sessions__qr-title {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  color: var(--accent-link);
  font-weight: 700;
}

.admin-sessions__dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--accent-mid-soft);
}

.admin-sessions__qr {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 180px;
  height: 180px;
  padding: 0.5rem;
  border: 1px solid var(--surface-card-border);
  border-radius: 16px;
  background: #ffffff;
  word-break: break-all;
  text-align: center;
}

.admin-sessions__qr-code {
  font-size: 11px;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  color: #0f3a2b;
}

.admin-sessions__qr-placeholder {
  width: 180px;
  height: 180px;
}

.admin-sessions__danger {
  color: var(--danger-text);
  border-color: var(--surface-card-border);
}

.admin-sessions__time {
  flex: 1 1 0;
  min-width: 8rem;
}
</style>
