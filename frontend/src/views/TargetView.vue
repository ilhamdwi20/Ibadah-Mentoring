<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { yaumiyahApi } from '@/api/yaumiyah'
import { ApiError } from '@/api/client'
import { formatDateShort } from '@/lib/dayLabel'
import { useYaumiyahStore } from '@/stores/yaumiyahScreen'
import type { YaumiyahTargets } from '@/types/fase5'

/**
 * P9 Target pribadi (FR-YMY-04, FR-YMY-08; BR-05, BR-16).
 *
 * - `jamaah` selalu 5x jumlah hari (tidak bisa diubah).
 * - Komponen lain 0..7 per pekan; tilawah 0..(halaman mushaf × 7).
 * - Perubahan berlaku mulai siklus berikutnya (`next_cycle_start`).
 */
const yaumiyah = useYaumiyahStore()

interface Row {
  key: string
  label: string
  hint: string
  value: number
  max: number
  fixed: boolean
}

const rows = ref<Row[]>([])
const payload = ref<YaumiyahTargets | null>(null)
const loading = ref(true)
const saving = ref(false)
const error = ref<string | null>(null)
const savedMessage = ref<string | null>(null)

const nextCycleLabel = computed(() =>
  payload.value ? formatDateShort(payload.value.next_cycle_start) : '',
)

function buildRows(targets: Record<string, number>): Row[] {
  const defs: Array<{ key: string; label: string; hint: string; max: number }> = [
    { key: 'jamaah', label: 'Shalat berjamaah', hint: 'wajib · 5 per hari (tetap)', max: 35 },
    { key: 'qiyam', label: 'Qiyamul lail', hint: '0–7 per pekan', max: 7 },
    { key: 'dhuha', label: 'Dhuha', hint: '0–7 per pekan', max: 7 },
    { key: 'rawatib', label: 'Rawatib', hint: '0–7 per pekan', max: 7 },
    { key: 'matsurat_am', label: "Al-Ma'tsurat pagi", hint: '0–7 per pekan', max: 7 },
    { key: 'matsurat_pm', label: "Al-Ma'tsurat petang", hint: '0–7 per pekan', max: 7 },
    { key: 'fasting', label: 'Puasa sunnah', hint: '0–7 per pekan', max: 7 },
    { key: 'tilawah', label: 'Tilawah (halaman)', hint: 'halaman per pekan', max: 604 * 7 },
  ]

  return defs.map((def) => {
    const raw = targets[def.key]
    const value = typeof raw === 'number' ? raw : 0
    return {
      key: def.key,
      label: def.label,
      hint: def.hint,
      value,
      max: def.max,
      fixed: def.key === 'jamaah',
    }
  })
}

function step(row: Row, delta: number): void {
  if (row.fixed) return
  const next = Math.min(row.max, Math.max(0, row.value + delta))
  row.value = next
}

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const response = await yaumiyahApi.targets()
    payload.value = response.data
    rows.value = buildRows(response.data.targets)
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat target.'
  } finally {
    loading.value = false
  }
}

async function save(): Promise<void> {
  saving.value = true
  error.value = null
  savedMessage.value = null
  try {
    const targets: Record<string, number> = {}
    for (const row of rows.value) {
      if (row.key === 'jamaah') continue
      targets[row.key] = row.value
    }
    const response = await yaumiyahApi.updateTargets(targets)
    payload.value = response.data
    savedMessage.value = `Target disimpan. Berlaku mulai ${formatDateShort(response.data.next_cycle_start)}.`
    await yaumiyah.loadTargets()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Gagal menyimpan target.'
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="page target">
    <RouterLink class="back-pill" :to="{ name: 'yaumiyah' }">‹ Kembali</RouterLink>

    <div>
      <h1>Target pekanan saya</h1>
      <p class="page-head__sub">Berlaku mulai siklus berikutnya.</p>
    </div>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="4" title="Memuat target" />

    <StateBlock
      v-else-if="error && rows.length === 0"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <template v-else>
      <p v-if="error" class="notice notice--error" role="alert">{{ error }}</p>
      <p v-if="savedMessage" class="notice" role="status">{{ savedMessage }}</p>

      <div class="card card--flat">
        <div v-for="(row, i) in rows" :key="row.key" class="row row--between row--nowrap target__row">
          <div>
            <p class="card__title">{{ row.label }}</p>
            <p class="tiny">{{ row.hint }}</p>
          </div>
          <div class="row row--nowrap target__controls">
            <button
              type="button"
              class="btn-round"
              :aria-label="`Kurangi ${row.label}`"
              :disabled="row.fixed || saving || row.value <= 0"
              @click="step(row, -1)"
            >
              −
            </button>
            <span class="target__value">{{ row.value }}</span>
            <button
              type="button"
              class="btn-round"
              :aria-label="`Tambah ${row.label}`"
              :disabled="row.fixed || saving || row.value >= row.max"
              @click="step(row, 1)"
            >
              +
            </button>
          </div>
          <span v-if="i === 0" class="visually-hidden">wajib</span>
        </div>
      </div>

      <p v-if="nextCycleLabel" class="tiny">
        Perubahan disimpan dengan effective_cycle_start siklus berikutnya ({{ nextCycleLabel }}).
        Laporan siklus lama tidak berubah (BR-19).
      </p>

      <button type="button" class="btn btn--block" :disabled="saving || loading" @click="save">
        {{ saving ? 'Menyimpan…' : 'Simpan target' }}
      </button>
    </template>
  </section>
</template>

<style scoped>
.target__row {
  padding: 0.875rem 1rem;
  min-height: 64px;
}

.target__row + .target__row {
  border-top: 1px solid var(--divider);
}

.target__controls {
  gap: 0.625rem;
}

.target__value {
  min-width: 2.75rem;
  text-align: center;
  font-size: 14px;
  font-weight: 700;
}
</style>
