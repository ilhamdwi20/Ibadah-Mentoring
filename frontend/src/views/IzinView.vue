<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { api, ApiError } from '@/api/client'
import { formatClock, formatDateShort } from '@/lib/dayLabel'
import type { MentoringSession } from '@/types/fase5'

/**
 * P10 Izin atau sakit (FR-MNT-04, BR-09).
 *
 * - Pilih sesi dari `GET /mentoring/my-sessions` yang masih menerima
 *   pengajuan (scheduled / open, belum cancelled).
 * - Status izin/sakit + alasan wajib (maks 255) sebelum `grace_end_at`.
 * - Pengajuan hanya dapat diubah sebelum sesi dimulai; setelahnya terkunci.
 * - Riwayat kehadiran sendiri dari `GET /mentoring/attendance/history`.
 */
type ExcuseStatus = 'izin' | 'sakit'

interface MySession extends MentoringSession {
  my_attendance?: {
    status: string
    reason?: string | null
    is_late?: boolean
  } | null
}

interface HistoryItem {
  session?: Partial<MentoringSession>
  status?: string
  reason?: string | null
  recorded_at?: string | null
  [key: string]: unknown
}

const sessions = ref<MySession[]>([])
const history = ref<HistoryItem[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const saving = ref(false)
const message = ref<string | null>(null)

const selectedId = ref<number | null>(null)
const status = ref<ExcuseStatus>('izin')
const reason = ref('')

const REASONS: Record<ExcuseStatus, string[]> = {
  izin: ['Keperluan keluarga', 'Dinas luar', 'Tugas pekerjaan', 'Sakit'],
  sakit: ['Demam', 'Rawat inap', 'Sakit kepala', 'Lainnya'],
}

const activeSessions = computed(() =>
  sessions.value.filter((session) => session.status !== 'cancelled'),
)

const selected = computed(() => sessions.value.find((s) => s.id === selectedId.value) ?? null)

const canSubmit = computed(() => selected.value !== null && reason.value.trim().length > 0 && !saving.value)

const selectedLocked = computed(() => {
  const session = selected.value
  if (!session) return false
  if (session.status === 'closed') return true
  return session.phase === 'ended' || session.phase === 'finalized' || session.phase === 'closed'
})

function sessionLabel(session: MySession): string {
  return `${session.title} · ${formatDateShort(session.planned_date)} · ${formatClock(session.start_at)}`
}

function sessionMeta(session: MySession): string {
  return `${session.title} · ${formatDateShort(session.planned_date)} · ${formatClock(session.start_at)}`
}

function statusText(value: string | undefined): string {
  if (!value) return '—'
  return value.charAt(0).toUpperCase() + value.slice(1)
}

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const [sessionResponse, historyResponse] = await Promise.all([
      api.get<MySession[]>('/mentoring/my-sessions'),
      api.get<HistoryItem[]>('/mentoring/attendance/history').catch(() => ({ data: [] as HistoryItem[] })),
    ])
    sessions.value = Array.isArray(sessionResponse.data) ? sessionResponse.data : []
    history.value = Array.isArray(historyResponse.data) ? historyResponse.data : []
    if (selectedId.value === null) {
      const first = activeSessions.value[0]
      selectedId.value = first ? first.id : null
    }
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat sesi.'
  } finally {
    loading.value = false
  }
}

async function submit(): Promise<void> {
  if (!selected.value) return
  saving.value = true
  message.value = null
  error.value = null
  try {
    await api.post(`/mentoring/sessions/${selected.value.id}/excuse`, {
      status: status.value,
      reason: reason.value.trim(),
    })
    message.value = 'Pengajuan tercatat di riwayat kehadiran.'
    reason.value = ''
    await load()
  } catch (caught) {
    if (caught instanceof ApiError) {
      if (caught.code === 'SESSION_CLOSED') {
        error.value = 'Sesi sudah tertutup. Pengajuan tidak dapat dikirim.'
      } else {
        error.value = caught.message
      }
    } else {
      error.value = 'Tidak dapat terhubung ke server.'
    }
  } finally {
    saving.value = false
  }
}

function pickReason(text: string): void {
  reason.value = text
}

onMounted(load)
</script>

<template>
  <section class="page izin">
    <RouterLink class="back-pill" :to="{ name: 'home' }">‹ Kembali</RouterLink>

    <div>
      <h1>Izin atau sakit</h1>
      <p class="page-head__sub">Ajukan sebelum sesi dimulai · alasan wajib diisi.</p>
    </div>

    <p v-if="message" class="notice" role="status">{{ message }}</p>
    <p v-if="error" class="notice notice--error" role="alert">{{ error }}</p>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="3" title="Memuat sesi" />

    <StateBlock
      v-else-if="!loading && activeSessions.length === 0"
      state="empty"
      message="Belum ada sesi kelompok yang bisa diajukan izin."
    />

    <template v-else>
      <div class="card stack--tight">
        <label class="label" for="izin-session">Pilih sesi</label>
        <select id="izin-session" v-model="selectedId" class="field">
          <option v-for="session in activeSessions" :key="session.id" :value="session.id">
            {{ sessionLabel(session) }}
          </option>
        </select>
        <p v-if="selected" class="tiny">{{ sessionMeta(selected) }}</p>
      </div>

      <div class="card stack--tight">
        <p class="label">Status</p>
        <div class="segmented" role="group" aria-label="Pilih status kehadiran">
          <button
            type="button"
            class="segmented__item"
            :aria-pressed="status === 'izin'"
            @click="status = 'izin'"
          >
            Izin
          </button>
          <button
            type="button"
            class="segmented__item"
            :aria-pressed="status === 'sakit'"
            @click="status = 'sakit'"
          >
            Sakit
          </button>
        </div>

        <div class="row">
          <button
            v-for="preset in REASONS[status]"
            :key="preset"
            type="button"
            class="chip chip--soft"
            @click="pickReason(preset)"
          >
            {{ preset }}
          </button>
        </div>

        <label class="label" for="izin-reason">Alasan</label>
        <textarea
          id="izin-reason"
          v-model="reason"
          class="field izin__textarea"
          maxlength="255"
          placeholder="Tulis alasan singkat (maks. 255 karakter)."
          rows="3"
        />
        <p class="tiny izin__counter">{{ reason.length }} / 255</p>

        <div class="notice">
          Pengajuan tercatat di riwayat kehadiran dan hanya dapat diubah sebelum sesi dimulai.
        </div>

        <button
          type="button"
          class="btn btn--block"
          :disabled="!canSubmit || selectedLocked"
          @click="submit"
        >
          {{ saving ? 'Mengirim…' : 'Kirim' }}
        </button>
        <RouterLink class="btn btn--ghost btn--block" :to="{ name: 'home' }">Batalkan</RouterLink>
        <p v-if="selectedLocked" class="notice notice--warning">
          Sesi ini sudah dimulai atau tertutup; pengajuan tidak dapat dikirim.
        </p>
      </div>
    </template>

    <h2 class="section-label">Riwayat</h2>

    <StateBlock
      v-if="!loading && history.length === 0"
      state="empty"
      message="Belum ada riwayat kehadiran."
    />

    <div v-else-if="history.length > 0" class="card card--flat">
      <div v-for="(item, i) in history" :key="i" class="list-row">
        <div>
          <p class="card__title">
            {{ item.session?.planned_date ? formatDateShort(item.session.planned_date) : 'Sesi' }} ·
            {{ statusText(item.status) }}
          </p>
          <p class="tiny">
            {{ item.session?.title ?? 'Sesi mentoring' }}
            <template v-if="item.reason"> · {{ item.reason }}</template>
          </p>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.izin__textarea {
  min-height: 88px;
  padding: 0.625rem 0.875rem;
  resize: vertical;
}

.izin__counter {
  text-align: right;
}
</style>
