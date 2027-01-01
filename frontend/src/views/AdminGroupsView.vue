<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import StateBlock from '@/components/StateBlock.vue'
import { api, ApiError } from '@/api/client'
import { WEEKDAYS } from '@/lib/weekday'
import type { AdminUser, GroupSummary } from '@/types/fase5'

/**
 * A2 Kelola kelompok (super admin; FR-AUTH-09, FR-GRP-01; BR-17).
 *
 * - Tabel kelompok: nama, pembina, hari mentoring (chip), jumlah peserta.
 * - Buat kelompok (nama, zona waktu, hari mentoring).
 * - Ubah hari mentoring: BR-17 menyatakan mengganti hari membuat ulang siklus
 *   berikutnya, laporan lama tidak berubah - peringatan tampil sebelum simpan.
 * - Pindahkan peserta antar kelompok (buka/tutup keanggotaan) lewat endpoint
 *   `/admin/users/{id}/memberships` dan `/memberships/close`.
 * - Penugasan pembina lewat `PUT /admin/groups/{id}/mentors`.
 */
const groups = ref<GroupSummary[]>([])
const mentors = ref<AdminUser[]>([])
const members = ref<AdminUser[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const actionError = ref<string | null>(null)
const actionMessage = ref<string | null>(null)
const busy = ref(false)

const selectedGroupId = ref<number | null>(null)
const showCreate = ref(false)
const newName = ref('')
const newTimezone = ref('Asia/Jakarta')
const newWeekday = ref(1)

const weekdayDraft = ref(1)

const selectedGroup = computed(() => groups.value.find((g) => g.id === selectedGroupId.value) ?? null)

const WEEKDAY_LABELS = WEEKDAYS

const selectMentorIds = ref<number[]>([])

const moveUserId = ref<number | null>(null)
const moveTargetGroupId = ref<number | null>(null)

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const [groupResult, mentorResult, userResult] = await Promise.all([
      api.get<GroupSummary[]>('/admin/groups'),
      api.get<AdminUser[]>('/admin/users', { role: 'admin', per_page: 200 }).catch(() => ({ data: [] as AdminUser[] })),
      api.get<AdminUser[]>('/admin/users', { role: 'user', per_page: 200 }).catch(() => ({ data: [] as AdminUser[] })),
    ])
    groups.value = Array.isArray(groupResult.data) ? groupResult.data : []
    mentors.value = Array.isArray(mentorResult.data) ? mentorResult.data : []
    members.value = Array.isArray(userResult.data) ? userResult.data : []
    if (selectedGroupId.value === null) {
      selectedGroupId.value = groups.value[0]?.id ?? null
    }
    syncDraft()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat kelompok.'
  } finally {
    loading.value = false
  }
}

function syncDraft(): void {
  const group = selectedGroup.value
  if (group) weekdayDraft.value = group.mentoring_weekday
}

function selectGroup(id: number): void {
  selectedGroupId.value = id
  syncDraft()
  actionMessage.value = null
  actionError.value = null
}

async function createGroup(): Promise<void> {
  busy.value = true
  actionError.value = null
  try {
    await api.post('/admin/groups', {
      name: newName.value.trim(),
      timezone: newTimezone.value,
      mentoring_weekday: newWeekday.value,
    })
    showCreate.value = false
    newName.value = ''
    actionMessage.value = 'Kelompok dibuat.'
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal membuat kelompok.'
  } finally {
    busy.value = false
  }
}

async function saveWeekday(): Promise<void> {
  const group = selectedGroup.value
  if (!group) return
  if (weekdayDraft.value === group.mentoring_weekday) {
    actionMessage.value = 'Hari mentoring tidak berubah.'
    return
  }
  const ok = window.confirm(
    'Mengganti hari mentoring membuat ulang siklus berikutnya. Laporan lama tidak berubah. Lanjutkan?',
  )
  if (!ok) {
    weekdayDraft.value = group.mentoring_weekday
    return
  }
  busy.value = true
  actionError.value = null
  try {
    await api.patch(`/admin/groups/${group.id}`, { mentoring_weekday: weekdayDraft.value })
    actionMessage.value = 'Hari mentoring disimpan. Siklus berikutnya dibuat ulang.'
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal menyimpan hari mentoring.'
  } finally {
    busy.value = false
  }
}

function toggleMentor(id: number): void {
  const list = new Set(selectMentorIds.value)
  if (list.has(id)) list.delete(id)
  else list.add(id)
  selectMentorIds.value = [...list]
}

async function saveMentors(): Promise<void> {
  const group = selectedGroup.value
  if (!group) return
  busy.value = true
  actionError.value = null
  try {
    await api.put(`/admin/groups/${group.id}/mentors`, { user_ids: selectMentorIds.value })
    actionMessage.value = 'Pembina kelompok disimpan.'
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal menugaskan pembina.'
  } finally {
    busy.value = false
  }
}

async function moveParticipant(): Promise<void> {
  if (!moveUserId.value || !moveTargetGroupId.value) {
    actionError.value = 'Pilih peserta dan kelompok tujuan.'
    return
  }
  if (moveTargetGroupId.value === selectedGroupId.value) {
    actionError.value = 'Pilih kelompok tujuan yang berbeda.'
    return
  }
  busy.value = true
  actionError.value = null
  try {
    // BR-14: satu peserta hanya punya satu keanggotaan aktif. Tutup dulu yang lama.
    await api.post(`/admin/users/${moveUserId.value}/memberships/close`, {})
    await api.post(`/admin/users/${moveUserId.value}/memberships`, {
      group_id: moveTargetGroupId.value,
    })
    actionMessage.value = 'Peserta dipindahkan ke kelompok tujuan.'
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal memindahkan peserta.'
  } finally {
    busy.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="page groups">
    <div class="page-head">
      <div>
        <h1>Kelola kelompok</h1>
        <p class="page-head__sub">Atur kelompok, pembina, dan jadwal mentoring.</p>
      </div>
      <button type="button" class="btn btn--sm" @click="showCreate = !showCreate">
        Buat kelompok
      </button>
    </div>

    <p v-if="actionError" class="notice notice--error" role="alert">{{ actionError }}</p>
    <p v-if="actionMessage" class="notice" role="status">{{ actionMessage }}</p>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="3" title="Memuat kelompok" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <StateBlock v-else-if="groups.length === 0" state="empty" message="Belum ada kelompok." />

    <template v-else>
      <div v-if="showCreate" class="card stack--tight">
        <p class="card__title">Buat kelompok</p>
        <label class="label" for="group-name">Nama kelompok</label>
        <input id="group-name" v-model="newName" class="field" type="text" maxlength="100" />
        <label class="label" for="group-tz">Zona waktu</label>
        <select id="group-tz" v-model="newTimezone" class="field">
          <option value="Asia/Jakarta">WIB (Asia/Jakarta)</option>
          <option value="Asia/Makassar">WITA (Asia/Makassar)</option>
          <option value="Asia/Jayapura">WIT (Asia/Jayapura)</option>
        </select>
        <label class="label" for="group-weekday">Hari mentoring</label>
        <select id="group-weekday" v-model.number="newWeekday" class="field">
          <option v-for="(label, index) in WEEKDAY_LABELS" :key="index" :value="index + 1">
            {{ label }}
          </option>
        </select>
        <button type="button" class="btn btn--block" :disabled="busy" @click="createGroup">
          Simpan kelompok
        </button>
      </div>

      <!-- Tabel kelompok -->
      <div class="card card--flat">
        <div class="groups__table-head row row--between">
          <span class="card__label">Kelompok</span>
          <span class="card__label">Hari</span>
        </div>
        <button
          v-for="group in groups"
          :key="group.id"
          type="button"
          class="list-row list-row--interactive"
          :class="{ 'list-row--soft': group.id === selectedGroupId }"
          @click="selectGroup(group.id)"
        >
          <div class="row row--nowrap groups__name">
            <span class="groups__icon" aria-hidden="true">{{ group.name.charAt(0).toUpperCase() }}</span>
            <div>
              <p class="card__title">{{ group.name }}</p>
              <p class="tiny">{{ group.timezone }}</p>
            </div>
          </div>
          <span class="chip chip--soft">{{ WEEKDAY_LABELS[group.mentoring_weekday - 1] }}</span>
        </button>
      </div>

      <p class="tiny">
        {{ groups.length }} kelompok aktif · pilih kelompok untuk mengatur detailnya.
      </p>

      <!-- Detail kelompok terpilih -->
      <div v-if="selectedGroup" class="card stack--tight">
        <p class="card__title">{{ selectedGroup.name }}</p>
        <p class="tiny">
          Hari mentoring saat ini: {{ WEEKDAY_LABELS[selectedGroup.mentoring_weekday - 1] }}
        </p>

        <label class="label" for="weekday-draft">Ubah hari mentoring</label>
        <select
          id="weekday-draft"
          v-model.number="weekdayDraft"
          class="field"
          :disabled="busy"
          @change="saveWeekday"
        >
          <option v-for="(label, index) in WEEKDAY_LABELS" :key="index" :value="index + 1">
            {{ label }}
          </option>
        </select>

        <div class="notice notice--warning">
          Mengganti hari membuat ulang siklus berikutnya. Laporan lama tidak berubah.
        </div>
      </div>

      <!-- Pembina -->
      <details class="card">
        <summary class="card__title">Pembina kelompok</summary>
        <div class="stack--tight groups__detail">
          <p class="tiny">Hanya akun pembina yang dapat ditugaskan.</p>
          <StateBlock
            v-if="mentors.length === 0"
            state="empty"
            message="Belum ada akun pembina."
          />
          <div v-else class="row">
            <button
              v-for="mentor in mentors"
              :key="mentor.id"
              type="button"
              class="chip"
              :class="selectMentorIds.includes(mentor.id) ? '' : 'chip--soft'"
              :aria-pressed="selectMentorIds.includes(mentor.id)"
              @click="toggleMentor(mentor.id)"
            >
              {{ mentor.name }}
            </button>
          </div>
          <button type="button" class="btn btn--sm btn--block" :disabled="busy" @click="saveMentors">
            Simpan pembina
          </button>
        </div>
      </details>

      <!-- Pindahkan peserta -->
      <details class="card">
        <summary class="card__title">Pindahkan peserta</summary>
        <div class="stack--tight groups__detail">
          <label class="label" for="move-user">Peserta</label>
          <select id="move-user" v-model="moveUserId" class="field">
            <option :value="null">Pilih peserta</option>
            <option v-for="user in members" :key="user.id" :value="user.id">
              {{ user.name }} ({{ user.username }})
            </option>
          </select>
          <label class="label" for="move-group">Ke kelompok</label>
          <select id="move-group" v-model="moveTargetGroupId" class="field">
            <option :value="null">Pilih kelompok</option>
            <option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option>
          </select>
          <button type="button" class="btn btn--sm btn--block" :disabled="busy" @click="moveParticipant">
            Pindahkan
          </button>
        </div>
      </details>
    </template>
  </section>
</template>

<style scoped>
.groups__name {
  gap: 0.625rem;
  min-width: 0;
}

.groups__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  border-radius: 50%;
  background: var(--accent-soft);
  color: var(--accent-on-dark);
  font-size: 11px;
  font-weight: 700;
  flex: 0 0 auto;
}

.groups__table-head {
  padding: 0.625rem 1rem;
}

.groups__detail {
  margin-top: 0.75rem;
}
</style>
