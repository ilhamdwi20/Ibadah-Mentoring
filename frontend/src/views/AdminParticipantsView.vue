<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { api, ApiError } from '@/api/client'
import type { AdminUser, CreatedUserPayload, GroupSummary } from '@/types/fase5'

/**
 * M6 Peserta binaan (FR-AUTH-01, 04, 05, 07, 08; SEC-02, SEC-03).
 *
 * - Cari peserta, Tambah akun (password sementara tampil sekali),
 *   Impor Excel (unggah berkas .xlsx; hasil validasi ditampilkan apa adanya).
 * - Status akun: Aktif / Menunggu login pertama / Menunggu persetujuan privasi
 *   / Nonaktif.
 * - Reset password, aktifkan kembali, nonaktifkan (cakupan kelompok).
 * - Kartu "Permintaan data" dan "Pengumuman" ditampilkan sebagai segera hadir:
 *   endpoint P2 belum tersedia.
 */
const users = ref<AdminUser[]>([])
const groups = ref<GroupSummary[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const actionError = ref<string | null>(null)
const actionMessage = ref<string | null>(null)
const busy = ref(false)

const query = ref('')

const showCreate = ref(false)
const newName = ref('')
const newUsername = ref('')
const newGender = ref<'L' | 'P' | ''>('')
const createdPassword = ref<string | null>(null)
const createdName = ref<string | null>(null)

const importFile = ref<File | null>(null)
const importSummary = ref<string | null>(null)

const filtered = computed(() => {
  const needle = query.value.trim().toLowerCase()
  if (!needle) return users.value
  return users.value.filter((user) =>
    `${user.name} ${user.username}`.toLowerCase().includes(needle),
  )
})

const waitingLogin = computed(() => users.value.filter((u) => u.must_change_password).length)
const activeCount = computed(() => users.value.filter((u) => !u.deactivated_at && !u.pending_group_id).length)

function initials(name: string): string {
  return name
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p.charAt(0).toUpperCase())
    .join('')
}

function statusOf(user: AdminUser): { label: string; chip: string } {
  if (user.deactivated_at) return { label: 'Nonaktif', chip: 'chip--soft' }
  if (user.pending_group_id) return { label: 'Menunggu persetujuan privasi', chip: 'chip--warning' }
  if (user.must_change_password) return { label: 'Menunggu login pertama', chip: 'chip--warning' }
  return { label: 'Aktif', chip: 'chip--accent' }
}

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const [userResult, groupResult] = await Promise.all([
      api.get<AdminUser[]>('/admin/users', { role: 'user', per_page: 200 }),
      api.get<GroupSummary[]>('/admin/my-groups'),
    ])
    users.value = Array.isArray(userResult.data) ? userResult.data : []
    groups.value = Array.isArray(groupResult.data) ? groupResult.data : []
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat peserta.'
  } finally {
    loading.value = false
  }
}

async function createAccount(): Promise<void> {
  busy.value = true
  actionError.value = null
  createdPassword.value = null
  try {
    const payload: Record<string, unknown> = {
      name: newName.value.trim(),
      username: newUsername.value.trim(),
    }
    if (newGender.value) payload.gender = newGender.value
    const response = await api.post<CreatedUserPayload>('/admin/users', payload)
    createdPassword.value = response.data.temporary_password
    createdName.value = response.data.user.name
    actionMessage.value = `Akun ${response.data.user.name} dibuat.`
    showCreate.value = false
    newName.value = ''
    newUsername.value = ''
    newGender.value = ''
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal membuat akun.'
  } finally {
    busy.value = false
  }
}

async function resetPassword(user: AdminUser): Promise<void> {
  const reason = window.prompt('Alasan reset password (wajib, tercatat audit):', '')
  if (reason === null) return
  if (reason.trim() === '') {
    actionError.value = 'Alasan reset wajib diisi.'
    return
  }
  busy.value = true
  actionError.value = null
  try {
    const response = await api.post<{ temporary_password?: string }>(
      `/admin/users/${user.id}/reset-password`,
      { reason: reason.trim() },
    )
    createdPassword.value = response.data?.temporary_password ?? null
    createdName.value = user.name
    actionMessage.value = `Password sementara ${user.name} dibuat (berlaku sekali).`
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal reset password.'
  } finally {
    busy.value = false
  }
}

async function toggleActive(user: AdminUser): Promise<void> {
  busy.value = true
  actionError.value = null
  try {
    if (user.deactivated_at) {
      await api.post(`/admin/users/${user.id}/reactivate`)
      actionMessage.value = `${user.name} diaktifkan kembali.`
    } else {
      const reason = window.prompt('Alasan menonaktifkan peserta (wajib):', '')
      if (reason === null) return
      if (reason.trim() === '') {
        actionError.value = 'Alasan wajib diisi.'
        return
      }
      await api.post(`/admin/users/${user.id}/deactivate`, { reason: reason.trim() })
      actionMessage.value = `${user.name} dinonaktifkan.`
    }
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal mengubah status akun.'
  } finally {
    busy.value = false
  }
}

function onImportChange(event: Event): void {
  const input = event.target as HTMLInputElement
  importFile.value = input.files?.[0] ?? null
  importSummary.value = null
}

async function importExcel(): Promise<void> {
  if (!importFile.value) {
    actionError.value = 'Pilih berkas .xlsx terlebih dahulu.'
    return
  }
  busy.value = true
  actionError.value = null
  importSummary.value = null
  try {
    const form = new FormData()
    form.append('file', importFile.value)
    const response = await fetch('/api/v1/admin/users/import', {
      method: 'POST',
      credentials: 'include',
      body: form,
      headers: { 'X-CSRF-TOKEN': readCsrf() ?? '' },
    })
    const payload = (await response.json()) as {
      data?: { created?: unknown[]; failed?: unknown[] };
      message?: string
      code?: string
    }
    if (!response.ok) {
      throw new Error(payload.message ?? 'Impor gagal.')
    }
    const created = Array.isArray(payload.data?.created) ? payload.data?.created.length : 0
    const failed = Array.isArray(payload.data?.failed) ? payload.data?.failed.length : 0
    importSummary.value = `Impor selesai: ${created} dibuat, ${failed} ditolak.`
    await load()
  } catch (caught) {
    actionError.value = caught instanceof Error ? caught.message : 'Impor gagal.'
  } finally {
    busy.value = false
  }
}

function readCsrf(): string | null {
  if (typeof document === 'undefined') return null
  const match = /(?:^|;\s*)ihm_csrf=([^;]+)/.exec(document.cookie)
  return match ? decodeURIComponent(match[1]) : null
}

onMounted(load)
</script>

<template>
  <section class="page participants">
    <div class="page-head">
      <div>
        <h1>Peserta</h1>
        <p class="page-head__sub">
          {{ groups.length > 0 ? `${groups[0]?.name} · ` : '' }}{{ users.length }} peserta ·
          {{ activeCount }} aktif · {{ waitingLogin }} menunggu login
        </p>
      </div>
      <RouterLink class="chip chip--soft" :to="{ name: 'admin-sessions' }">Sesi</RouterLink>
    </div>

    <label class="visually-hidden" for="participants-search">Cari peserta</label>
    <input
      id="participants-search"
      v-model="query"
      class="field"
      type="search"
      placeholder="Cari peserta"
      autocomplete="off"
    />

    <div class="row">
      <button type="button" class="btn btn--sm participants__btn" @click="showCreate = !showCreate">
        Tambah akun
      </button>
      <RouterLink class="btn btn--secondary btn--sm participants__btn" :to="{ name: 'admin-reports' }">
        Laporan
      </RouterLink>
    </div>

    <p v-if="actionError" class="notice notice--error" role="alert">{{ actionError }}</p>
    <p v-if="actionMessage" class="notice" role="status">{{ actionMessage }}</p>

    <!-- Password sementara tampil sekali (FR-AUTH-07) -->
    <div v-if="createdPassword" class="card card--soft stack--tight" role="alert">
      <p class="card__title">Password sementara · {{ createdName }}</p>
      <p class="participants__password">{{ createdPassword }}</p>
      <p class="tiny">
        Tampil sekali. Bacakan ke peserta; password sementara wajib diganti saat login pertama.
      </p>
      <button type="button" class="btn btn--sm btn--secondary" @click="createdPassword = null">
        Sembunyikan
      </button>
    </div>

    <!-- Form tambah akun -->
    <div v-if="showCreate" class="card stack--tight">
      <p class="card__title">Buat akun peserta</p>
      <p class="tiny">Tanpa pendaftaran mandiri.</p>
      <label class="label" for="new-name">Nama</label>
      <input id="new-name" v-model="newName" class="field" type="text" maxlength="120" />
      <label class="label" for="new-username">Username</label>
      <input id="new-username" v-model="newUsername" class="field" type="text" maxlength="50" autocomplete="off" />
      <label class="label" for="new-gender">Jenis kelamin (untuk fitur halangan)</label>
      <select id="new-gender" v-model="newGender" class="field">
        <option value="">Tidak disebutkan</option>
        <option value="L">Laki-laki</option>
        <option value="P">Perempuan</option>
      </select>
      <button type="button" class="btn btn--block" :disabled="busy" @click="createAccount">
        Buat akun
      </button>
    </div>

    <!-- Impor Excel -->
    <details class="card">
      <summary class="card__title">Impor Excel</summary>
      <div class="stack--tight participants__import">
        <label class="label" for="import-file">Berkas .xlsx</label>
        <input id="import-file" class="field" type="file" accept=".xlsx" @change="onImportChange" />
        <button type="button" class="btn btn--sm btn--block" :disabled="busy" @click="importExcel">
          {{ busy ? 'Mengimpor…' : 'Impor peserta' }}
        </button>
        <p v-if="importSummary" class="notice" role="status">{{ importSummary }}</p>
      </div>
    </details>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="4" title="Memuat peserta" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <StateBlock
      v-else-if="filtered.length === 0"
      state="empty"
      :message="query ? 'Tidak ada peserta yang cocok.' : 'Belum ada peserta pada kelompok yang Anda bina.'"
    />

    <template v-else>
      <div class="card stack--tight" v-for="user in filtered" :key="user.id">
        <div class="row row--between row--nowrap">
          <div class="row row--nowrap participants__person">
            <span class="avatar">{{ initials(user.name) }}</span>
            <div>
              <p class="card__title">{{ user.name }}</p>
              <p class="tiny">
                {{ user.username }}
                <template v-if="user.group_name"> · {{ user.group_name }}</template>
              </p>
            </div>
          </div>
          <span class="chip" :class="statusOf(user).chip">{{ statusOf(user).label }}</span>
        </div>

        <div class="row">
          <button
            type="button"
            class="btn btn--sm btn--soft"
            :disabled="busy"
            @click="resetPassword(user)"
          >
            Reset password
          </button>
          <button
            type="button"
            class="btn btn--sm"
            :class="user.deactivated_at ? 'btn--soft' : 'btn--danger'"
            :disabled="busy"
            @click="toggleActive(user)"
          >
            {{ user.deactivated_at ? 'Aktifkan kembali' : 'Keluarkan peserta' }}
          </button>
        </div>
      </div>
    </template>

    <div class="row">
      <div class="card participants__soon">
        <p class="card__title">Permintaan data</p>
        <p class="tiny">Segera hadir · belum tersedia di API.</p>
      </div>
      <div class="card participants__soon">
        <p class="card__title">Pengumuman</p>
        <p class="tiny">Segera hadir · belum tersedia di API.</p>
      </div>
    </div>

    <p class="tiny participants__footnote">
      Akun dibuat admin · tidak ada pendaftaran mandiri.
    </p>
  </section>
</template>

<style scoped>
.participants__btn {
  flex: 1 1 0;
}

.participants__person {
  gap: 0.625rem;
  min-width: 0;
}

.participants__password {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 16px;
  font-weight: 700;
  letter-spacing: 0.05em;
  color: var(--accent-primary-strong);
}

.participants__import {
  margin-top: 0.75rem;
}

.participants__soon {
  flex: 1 1 0;
  min-width: 8rem;
}

.participants__footnote {
  text-align: center;
}
</style>
