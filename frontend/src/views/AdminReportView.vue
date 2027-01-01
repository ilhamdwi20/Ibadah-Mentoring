<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { api, ApiError } from '@/api/client'
import { formatDateShort } from '@/lib/dayLabel'
import { addDaysString } from '@/lib/yaumiyahScreen'
import type { AttendanceReport, AttendanceReportRow, GroupSummary } from '@/types/fase5'

/**
 * M3 Laporan kelompok (FR-RPT-01..06; BR-10, BR-13, BR-19).
 *
 * - Periode Pekanan / Bulanan / Tahunan dihitung dari hari ini (pekan 7 hari,
 *   bulan berjalan, tahun berjalan).
 * - Kartu hijau: persentase kehadiran kelompok + jumlah sesi.
 * - Tabel "Kehadiran per peserta" (tanpa sesi → "—", bukan 0%).
 * - Daftar "Perlu disapa" (FR-RPT-04: 2 sesi closed berturut-turut Alpa).
 * - Ekspor Excel/PDF lewat endpoint terautentikasi (audit EXPORT_GENERATED).
 */
type Period = 'weekly' | 'monthly' | 'yearly'

interface NeedsGreeting {
  user_ids: number[]
}

const groups = ref<GroupSummary[]>([])
const groupId = ref<number | null>(null)
const period = ref<Period>('weekly')

const report = ref<AttendanceReport | null>(null)
const needsGreeting = ref<number[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const exportError = ref<string | null>(null)
const exporting = ref<'xlsx' | 'pdf' | null>(null)

const PERIOD_LABEL: Record<Period, string> = {
  weekly: 'Pekanan',
  monthly: 'Bulanan',
  yearly: 'Tahunan',
}

const PERIOD_TYPE: Record<Period, 'cycle' | 'monthly' | 'yearly'> = {
  weekly: 'cycle',
  monthly: 'monthly',
  yearly: 'yearly',
}

function todayString(): string {
  const now = new Date()
  const pad = (n: number): string => String(n).padStart(2, '0')
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
}

const range = computed<{ start: string; end: string }>(() => {
  const today = todayString()
  if (period.value === 'weekly') {
    return { start: addDaysString(today, -6), end: today }
  }
  if (period.value === 'monthly') {
    const [y, m] = today.split('-')
    const end = new Date(Number(y), Number(m), 0)
    const pad = (n: number): string => String(n).padStart(2, '0')
    return { start: `${y}-${m}-01`, end: `${y}-${m}-${pad(end.getDate())}` }
  }
  return { start: `${today.slice(0, 4)}-01-01`, end: `${today.slice(0, 4)}-12-31` }
})

const overall = computed(() => {
  const r = report.value
  if (!r || r.rows.length === 0) return null
  const assessed = r.rows.filter((row) => row.percentage !== null)
  if (assessed.length === 0) return { percent: null as number | null, sessions: r.sessions }
  const total = assessed.reduce((sum, row) => sum + (row.percentage ?? 0), 0)
  return { percent: Math.round(total / assessed.length), sessions: r.sessions }
})

const needsRows = computed(() =>
  report.value?.rows.filter((row) => needsGreeting.value.includes(row.user_id)) ?? [],
)

const sortedRows = computed(() => {
  const rows = [...(report.value?.rows ?? [])]
  return rows.sort((a, b) => (b.percentage ?? -1) - (a.percentage ?? -1))
})

const periodLabel = computed(() =>
  report.value
    ? `${report.value.group_name} · ${formatDateShort(report.value.period_start)} – ${formatDateShort(report.value.period_end)}`
    : '',
)

function initials(name: string): string {
  return name
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p.charAt(0).toUpperCase())
    .join('')
}

async function load(): Promise<void> {
  if (!groupId.value) {
    loading.value = false
    return
  }
  loading.value = true
  error.value = null
  try {
    const type = PERIOD_TYPE[period.value]
    const response = await api.get<AttendanceReport>('/mentoring/reports/attendance', {
      group_id: groupId.value,
      period_type: type,
      period_start: range.value.start,
      period_end: range.value.end,
    })
    report.value = response.data
    try {
      const greeting = await api.get<NeedsGreeting>('/mentoring/reports/needs-greeting', {
        group_id: groupId.value,
      })
      needsGreeting.value = Array.isArray(greeting.data?.user_ids) ? greeting.data.user_ids : []
    } catch {
      needsGreeting.value = []
    }
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat laporan.'
    report.value = null
  } finally {
    loading.value = false
  }
}

async function changePeriod(next: Period): Promise<void> {
  if (period.value === next) return
  period.value = next
  await load()
}

async function changeGroup(): Promise<void> {
  await load()
}

async function exportReport(format: 'xlsx' | 'pdf'): Promise<void> {
  if (!groupId.value) return
  exporting.value = format
  exportError.value = null
  try {
    const params = new URLSearchParams({
      format,
      group_id: String(groupId.value),
      period_type: PERIOD_TYPE[period.value],
      period_start: range.value.start,
      period_end: range.value.end,
    })
    const response = await fetch(`/api/v1/mentoring/reports/attendance/export?${params.toString()}`, {
      credentials: 'include',
      headers: { Accept: '*/*' },
    })
    if (!response.ok) {
      throw new Error('Ekspor gagal. Coba lagi.')
    }
    const blob = await response.blob()
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `laporan-kehadiran-${range.value.start}-${range.value.end}.${format}`
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch (caught) {
    exportError.value = caught instanceof Error ? caught.message : 'Ekspor gagal.'
  } finally {
    exporting.value = null
  }
}

onMounted(async () => {
  try {
    const groupResult = await api.get<GroupSummary[]>('/admin/my-groups')
    groups.value = Array.isArray(groupResult.data) ? groupResult.data : []
    groupId.value = groups.value[0]?.id ?? null
  } catch {
    groups.value = []
  }
  await load()
})

function percentBar(row: AttendanceReportRow): number {
  return row.percentage === null ? 0 : Math.max(0, Math.min(100, Math.round(row.percentage)))
}
</script>

<template>
  <section class="page report">
    <div class="page-head">
      <div>
        <h1>Laporan</h1>
        <p class="page-head__sub">Rekap kehadiran dan yaumiyah kelompok</p>
      </div>
      <RouterLink class="chip chip--soft" :to="{ name: 'admin-sessions' }">Sesi</RouterLink>
    </div>

    <StateBlock
      v-if="groups.length === 0 && !loading"
      state="empty"
      message="Belum ada kelompok yang Anda bina."
    />

    <template v-else>
      <select
        v-if="groups.length > 1"
        v-model="groupId"
        class="field"
        aria-label="Pilih kelompok"
        @change="changeGroup"
      >
        <option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option>
      </select>

      <div class="segmented" role="group" aria-label="Periode laporan">
        <button
          v-for="key in (['weekly', 'monthly', 'yearly'] as Period[])"
          :key="key"
          type="button"
          class="segmented__item"
          :aria-pressed="period === key"
          @click="changePeriod(key)"
        >
          {{ PERIOD_LABEL[key] }}
        </button>
      </div>

      <div class="card row row--between row--nowrap">
        <span class="card__title">{{ periodLabel || 'Periode laporan' }}</span>
        <span v-if="report" class="chip chip--accent">{{ report.status_label }}</span>
      </div>

      <StateBlock v-if="loading" state="loading" :skeleton-rows="4" title="Memuat laporan" />

      <StateBlock
        v-else-if="error"
        state="error"
        :message="error"
        action-label="Coba lagi"
        @action="load"
      />

      <StateBlock v-else-if="!report" state="empty" message="Belum ada laporan untuk periode ini." />

      <template v-else>
        <div class="card card--accent report__summary">
          <div class="report__summary-deco" aria-hidden="true" />
          <p class="report__summary-label">Kehadiran kelompok</p>
          <p class="report__summary-value">
            {{ overall?.percent !== null && overall?.percent !== undefined ? `${overall.percent}%` : '—' }}
          </p>
          <p class="report__summary-sub">
            {{ overall?.sessions ?? 0 }} sesi closed · rata-rata persentase peserta
          </p>
        </div>

        <div class="card card--flat">
          <div class="list-row">
            <span class="card__label">Kehadiran per peserta</span>
            <span class="tiny">{{ report.rows.length }} peserta</span>
          </div>
          <div v-for="row in sortedRows" :key="row.user_id" class="report__row">
            <div class="row row--between row--nowrap">
              <div class="row row--nowrap report__person">
                <span class="avatar report__avatar">{{ initials(row.name) }}</span>
                <div>
                  <p class="card__title">{{ row.name }}</p>
                  <p class="tiny">
                    H {{ row.hadir }} · I {{ row.izin }} · S {{ row.sakit }} · A {{ row.alpa }}
                    <template v-if="row.terlambat > 0"> · terlambat {{ row.terlambat }}</template>
                  </p>
                </div>
              </div>
              <span class="report__pct">{{ row.percentage_label }}</span>
            </div>
            <div
              v-if="row.percentage !== null"
              class="progress"
              role="progressbar"
              :aria-valuenow="percentBar(row)"
              aria-valuemin="0"
              aria-valuemax="100"
              :aria-label="`Kehadiran ${row.name}`"
            >
              <div class="progress__value" :style="{ width: `${percentBar(row)}%` }" />
            </div>
          </div>
        </div>

        <p class="tiny">
          Hanya periode Final · tanggal halangan tidak ditampilkan. Tanpa sesi closed, persentase
          ditulis "—" (BR-10).
        </p>

        <div v-if="needsRows.length > 0" class="card card--warning stack--tight">
          <p class="card__title">Perlu disapa</p>
          <div v-for="row in needsRows" :key="row.user_id">
            <p class="strong">{{ row.name }}</p>
            <p class="tiny">Tidak hadir 2 sesi berturut-turut</p>
          </div>
        </div>

        <p v-if="exportError" class="notice notice--error" role="alert">{{ exportError }}</p>

        <div class="row">
          <button
            type="button"
            class="btn btn--soft report__export"
            :disabled="exporting !== null"
            @click="exportReport('xlsx')"
          >
            {{ exporting === 'xlsx' ? 'Menyiapkan…' : 'Ekspor Excel' }}
          </button>
          <button
            type="button"
            class="btn btn--secondary report__export"
            :disabled="exporting !== null"
            @click="exportReport('pdf')"
          >
            {{ exporting === 'pdf' ? 'Menyiapkan…' : 'Ekspor PDF' }}
          </button>
        </div>
      </template>
    </template>
  </section>
</template>

<style scoped>
.report__summary {
  position: relative;
  overflow: hidden;
}

.report__summary-deco {
  position: absolute;
  right: -20px;
  top: -20px;
  width: 150px;
  height: 150px;
  border-radius: 50%;
  background: var(--accent-decor);
}

.report__summary-label {
  font-size: var(--font-size-small);
  font-weight: 500;
  color: var(--text-on-accent-muted);
}

.report__summary-value {
  font-size: 40px;
  font-weight: 700;
  line-height: 1.1;
  color: #ffffff;
}

.report__summary-sub {
  font-size: var(--font-size-tiny);
  color: var(--text-on-accent-muted);
}

.report__row {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.75rem 1rem;
}

.report__row + .report__row {
  border-top: 1px solid var(--divider);
}

.report__person {
  gap: 0.625rem;
  min-width: 0;
}

.report__avatar {
  background: var(--accent-soft);
  color: var(--accent-primary-strong);
}

.report__pct {
  font-size: var(--font-size-body);
  font-weight: 700;
  color: var(--accent-primary);
  white-space: nowrap;
}

.report__export {
  flex: 1 1 0;
}
</style>
