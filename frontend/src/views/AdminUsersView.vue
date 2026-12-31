<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, ApiError } from '@/api/client'
import type { Group, User } from '@/types/api'

/**
 * Daftar peserta dalam cakupan kelompok pembina (FR-AUTH-01, FR-AUTH-09).
 * Semua pembatasan cakupan terjadi di server; daftar ini bisa kosong.
 */
const users = ref<User[]>([])
const groups = ref<Group[]>([])
const loading = ref(true)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  loading.value = true
  error.value = null

  try {
    const [userResult, groupResult] = await Promise.all([
      api.get<User[]>('/admin/users', { role: 'user' }),
      api.get<Group[]>('/admin/my-groups'),
    ])

    users.value = userResult.data
    groups.value = groupResult.data
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat data.'
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="admin stack">
    <div class="card stack">
      <h1>Peserta</h1>
      <p class="muted">
        Kelompok yang Anda bina: {{ groups.length }}
      </p>
    </div>

    <div class="card">
      <p v-if="loading" class="muted">Memuat…</p>

      <p v-else-if="error" class="admin__error" role="alert">
        {{ error }}
      </p>

      <p v-else-if="users.length === 0" class="muted">
        Belum ada peserta pada kelompok yang Anda bina.
      </p>

      <table v-else class="admin__table">
        <caption class="visually-hidden">Daftar peserta binaan</caption>
        <thead>
          <tr>
            <th scope="col">Nama</th>
            <th scope="col">Username</th>
            <th scope="col">Status</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="user in users" :key="user.id">
            <td>{{ user.name }}</td>
            <td>{{ user.username }}</td>
            <td>
              <span v-if="user.deactivated_at">Nonaktif</span>
              <span v-else-if="user.pending_group_id">Menunggu persetujuan privasi</span>
              <span v-else>Aktif</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>

<style scoped>
.admin__table {
  width: 100%;
  border-collapse: collapse;
}

.admin__table th,
.admin__table td {
  text-align: left;
  padding: 0.75rem 0.5rem;
  border-bottom: 1px solid var(--surface-field-border);
}

.admin__table th {
  color: var(--text-secondary);
  font-weight: 600;
  font-size: 0.875rem;
}

.admin__error {
  margin: 0;
  color: var(--danger-text);
  font-size: 0.875rem;
}
</style>
