<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, ApiError } from '@/api/client'
import StateBlock from '@/components/StateBlock.vue'
import type { Group, User } from '@/types/api'

/**
 * Daftar peserta dalam cakupan kelompok pembina (FR-AUTH-01, FR-AUTH-09).
 * Semua pembatasan cakupan terjadi di server; daftar ini bisa kosong.
 * Fase 5: tampilan kartu mengikuti gaya "Peserta" pada admin Figma.
 */
const users = ref<User[]>([])
const groups = ref<Group[]>([])
const loading = ref(true)
const error = ref<string | null>(null)

function statusLabel(user: User): string {
  if (user.deactivated_at) return 'Nonaktif'
  if (user.pending_group_id) return 'Menunggu persetujuan privasi'
  return 'Aktif'
}

function statusTone(user: User): string {
  if (user.deactivated_at) return 'chip--danger'
  if (user.pending_group_id) return 'chip--warning'
  return 'chip--accent'
}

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
  <section class="page admin-users">
    <div class="page-head">
      <div>
        <h1>Peserta</h1>
        <p class="page-head__sub">Kelompok yang Anda bina: {{ groups.length }}</p>
      </div>
    </div>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="4" title="Memuat peserta" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <StateBlock
      v-else-if="users.length === 0"
      state="empty"
      message="Belum ada peserta pada kelompok yang Anda bina."
    />

    <div v-else class="card card--flat admin-users__list" aria-label="Daftar peserta binaan">
      <div v-for="user in users" :key="user.id" class="list-row admin-users__row">
        <span class="avatar avatar--sm" aria-hidden="true">
          {{ user.name.charAt(0).toUpperCase() }}
        </span>
        <span class="admin-users__body">
          <span class="card__title">{{ user.name }}</span>
          <span class="tiny">{{ user.username }}</span>
        </span>
        <span class="chip" :class="statusTone(user)">{{ statusLabel(user) }}</span>
      </div>
    </div>
  </section>
</template>

<style scoped>
.admin-users__list {
  padding: 0;
}

.admin-users__row {
  gap: 0.75rem;
  min-height: 56px;
}

.admin-users__body {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  min-width: 0;
  gap: 0.125rem;
}

.avatar--sm {
  width: 34px;
  height: 34px;
  border-radius: 50%;
  background: var(--accent-soft);
  color: var(--accent-primary);
  font-weight: 700;
  font-size: var(--font-size-tiny);
}
</style>
