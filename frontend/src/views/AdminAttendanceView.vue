<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { api, ApiError } from '@/api/client'
import { formatClock, formatDateShort } from '@/lib/dayLabel'
import type { AttendanceRow, AttendanceStatusValue, MentoringSession } from '@/types/fase5'

/**
 * M2 Kehadiran sesi (FR-MNT-07, FR-MNT-11, FR-MNT-12, FR-MNT-13) dan
 * M5 Pemateri & notulensi (FR-MNT-07).
 *
 * - Daftar peserta sesi beserta status kehadiran. Status dari scan QR
 *   ditandai "perangkat dikenali"/"terlambat"; yang dicatat manual
 *   ditandai "Dicatat manual oleh pembina".
 * - Ubah status memakai alasan wajib (masuk mentoring_attendance_logs).
 * - Headcount fisik dengan selisih (hadir - headcount) tampil apa adanya.
 * - Tab "Pemateri dan notulensi" menyunting `speaker` dan `notes` sesi.
 */
const route = useRoute()
const sessionId = computed(() => Number(route.params.id))

const session = ref<MentoringSession | null>(null)
const rows = ref<AttendanceRow[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const actionError = ref<string | null>(null)
const actionMessage = ref<string | null>(null)
const busy = ref(false)

const query = ref('')
const reason = ref('')
const headcount = ref<number>(0)
const tab = ref<'attendance' | 'notes'>(route.query.tab === 'notes' ? 'notes' : 'attendance')

const speaker = ref('')
const notes = ref('')

const STATUS_OPTIONS: Array<{ value: AttendanceStatusValue; label: string }> = [
  { value: 'hadir', label: 'Hadir' },
  { value: 'izin', label: 'Izin' },
  { value: 'sakit', label: 'Sakit' },
  { value: 'alpa', label: 'Alpa' },
  { value: 'belum', label: 'Belum' },
]

const filtered = computed(() => {
  const needle = query.value.trim().toLowerCase()
  if (!needle) return rows.value
  return rows.value.filter((row) =>
    `${row.name ?? ''} ${row.username ?? ''}`.toLowerCase().includes(needle),
  )
})

const subline = computed(() => {
  const s = session.value
  if (!s) return ''
  return `${formatDateShort(s.planned_date)} · ${formatClock(s.start_at)}`
})

const hadirCount = computed(() => rows.value.filter((row) => row.status === 'hadir').length)

const difference = computed(() => headcount.value - hadirCount.value)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const response = await api.get<AttendanceRow[]>(
      `/mentoring/sessions/${sessionId.value}/attendances`,
    )
    rows.value = Array.isArray(response.data) ? response.data : []
    const meta = (response.meta ?? {}) as { session?: MentoringSession; headcount_summary?: { headcount: number | null } }
    session.value = meta.session ?? session.value
    headcount.value = meta.headcount_summary?.headcount ?? session.value?.headcount ?? 0
    speaker.value = session.value?.speaker ?? ''
    notes.value = session.value?.notes ?? ''
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat kehadiran.'
  } finally {
    loading.value = false
  }
}

async function setStatus(row: AttendanceRow, next: AttendanceStatusValue): Promise<void> {
  if (next === row.status) return
  if (reason.value.trim() === '') {
    actionError.value = 'Alasan perubahan wajib diisi sebelum mengubah status.'
    return
  }
  busy.value = true
  actionError.value = null
  actionMessage.value = null
  try {
    await api.post(`/mentoring/sessions/${sessionId.value}/attendances/${row.user_id}`, {
      status: next,
      reason: reason.value.trim(),
    })
    row.status = next
    actionMessage.value = `Status ${row.name ?? 'peserta'} diubah menjadi ${next}.`
    reason.value = ''
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal mengubah status.'
  } finally {
    busy.value = false
  }
}

async function saveHeadcount(): Promise<void> {
  busy.value = true
  actionError.value = null
  actionMessage.value = null
  try {
    await api.put(`/mentoring/sessions/${sessionId.value}/headcount`, {
      headcount: Math.max(0, Math.floor(headcount.value)),
    })
    actionMessage.value = 'Jumlah hadir fisik disimpan.'
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal menyimpan headcount.'
  } finally {
    busy.value = false
  }
}

async function saveNotes(): Promise<void> {
  busy.value = true
  actionError.value = null
  actionMessage.value = null
  try {
    await api.patch(`/mentoring/sessions/${sessionId.value}`, {
      speaker: speaker.value.trim() === '' ? null : speaker.value.trim(),
      notes: notes.value,
    })
    actionMessage.value = 'Pemateri dan notulensi disimpan.'
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal menyimpan notulensi.'
  } finally {
    busy.value = false
  }
}

function incrementHeadcount(): void {
  headcount.value += 1
}

function decrementHeadcount(): void {
  if (headcount.value > 0) headcount.value -= 1
}

function initials(name: string | undefined): string {
  if (!name) return '?'
  return name
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p.charAt(0).toUpperCase())
    .join('')
}

function rowNote(row: AttendanceRow): string {
  if (row.status === 'belum') return 'Belum tercatat'
  if (row.recorded_at === null || row.recorded_at === undefined) return 'Dicatat manual oleh pembina'
  if (row.is_flagged) return 'Scanned · perangkat sama terdeteksi'
  if (row.is_late) return 'Scan · terlambat'
  return 'Perangkat dikenali'
}

function statusChipClass(value: string): string {
  if (value === 'hadir') return 'chip--accent'
  if (value === 'izin') return 'chip--warning'
  if (value === 'sakit') return 'chip--danger'
  return 'chip--soft'
}

onMounted(load)
</script>

<template>
  <section class="page attendance">
    <RouterLink class="back-pill" :to="{ name: 'admin-sessions' }">‹ Sesi</RouterLink>

    <div>
      <h1>{{ tab === 'notes' ? 'Pemateri dan notulensi' : 'Kehadiran' }}</h1>
      <p class="page-head__sub">{{ subline }}</p>
    </div>

    <div class="segmented" role="group" aria-label="Tab sesi">
      <button
        type="button"
        class="segmented__item"
        :aria-pressed="tab === 'attendance'"
        @click="tab = 'attendance'"
      >
        Kehadiran
      </button>
      <button
        type="button"
        class="segmented__item"
        :aria-pressed="tab === 'notes'"
        @click="tab = 'notes'"
      >
        Pemateri &amp; notulensi
      </button>
    </div>

    <p v-if="actionError" class="notice notice--error" role="alert">{{ actionError }}</p>
    <p v-if="actionMessage" class="notice" role="status">{{ actionMessage }}</p>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="4" title="Memuat kehadiran" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <!-- Tab: Kehadiran -->
    <template v-else-if="tab === 'attendance'">
      <label class="visually-hidden" for="attendance-search">Cari peserta</label>
      <input
        id="attendance-search"
        v-model="query"
        class="field"
        type="search"
        placeholder="Cari peserta"
        autocomplete="off"
      />

      <StateBlock
        v-if="filtered.length === 0"
        state="empty"
        :message="query ? 'Tidak ada peserta yang cocok.' : 'Belum ada peserta tercatat pada sesi ini.'"
      />

      <div v-else class="card card--flat">
        <div v-for="row in filtered" :key="row.user_id" class="list-row attendance__row">
          <div class="row row--nowrap attendance__person">
            <span class="avatar">{{ initials(row.name) }}</span>
            <div>
              <p class="card__title">{{ row.name ?? 'Peserta' }}</p>
              <p class="tiny">{{ rowNote(row) }}</p>
            </div>
          </div>

          <div class="row row--nowrap attendance__status">
            <span class="chip" :class="statusChipClass(row.status)">{{ row.status }}</span>
            <select
              class="field attendance__select"
              :value="row.status"
              :aria-label="`Ubah status ${row.name ?? 'peserta'}`"
              :disabled="busy"
              @change="(event) => setStatus(row, (event.target as HTMLSelectElement).value as AttendanceStatusValue)"
            >
              <option v-for="option in STATUS_OPTIONS" :key="option.value" :value="option.value">
                {{ option.label }}
              </option>
            </select>
          </div>
        </div>
      </div>

      <div class="card stack--tight">
        <label class="label" for="attendance-reason">Alasan perubahan · wajib diisi</label>
        <input
          id="attendance-reason"
          v-model="reason"
          class="field"
          type="text"
          maxlength="255"
          placeholder="Tuliskan alasan perubahan status…"
        />
        <p class="tiny">Perubahan status tercatat di riwayat audit.</p>
      </div>

      <div class="card row row--between row--nowrap">
        <div>
          <p class="card__title">Jumlah hadir fisik · selisih {{ difference }}</p>
          <p class="tiny">Headcount {{ headcount }} · hadir {{ hadirCount }}</p>
        </div>
        <div class="row row--nowrap attendance__counter">
          <button type="button" class="btn-round" aria-label="Kurangi hadir" @click="decrementHeadcount">−</button>
          <span class="strong">{{ headcount }}</span>
          <button type="button" class="btn-round" aria-label="Tambah hadir" @click="incrementHeadcount">+</button>
        </div>
      </div>

      <button type="button" class="btn btn--block" :disabled="busy" @click="saveHeadcount">
        Simpan
      </button>
    </template>

    <!-- Tab: Pemateri dan notulensi -->
    <template v-else>
      <div class="card stack--tight">
        <label class="label" for="session-speaker">Pemateri</label>
        <input
          id="session-speaker"
          v-model="speaker"
          class="field"
          type="text"
          maxlength="150"
          placeholder="Nama pemateri"
        />
        <label class="label" for="session-notes">Notulensi</label>
        <textarea
          id="session-notes"
          v-model="notes"
          class="field attendance__notes"
          rows="8"
          maxlength="20000"
          placeholder="Catatan jalannya sesi…"
        />
        <p class="tiny">Teks biasa (tidak dirender sebagai HTML).</p>
        <button type="button" class="btn btn--block" :disabled="busy" @click="saveNotes">
          Simpan notulensi
        </button>
      </div>
    </template>
  </section>
</template>

<style scoped>
.attendance__row {
  min-height: 72px;
  flex-wrap: wrap;
}

.attendance__person {
  flex: 1 1 auto;
  min-width: 8rem;
}

.attendance__status {
  gap: 0.5rem;
}

.attendance__select {
  min-height: 32px;
  width: auto;
  padding: 0 0.5rem;
  font-size: var(--font-size-tiny);
}

.attendance__counter {
  gap: 0.625rem;
}

.attendance__notes {
  min-height: 160px;
  padding: 0.625rem 0.875rem;
  resize: vertical;
}
</style>
