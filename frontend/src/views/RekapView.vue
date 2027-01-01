<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { yaumiyahApi, cyclesApi } from '@/api/yaumiyah'
import { ApiError } from '@/api/client'
import { formatRange } from '@/lib/dayLabel'
import { compliance, YMY_BY_KEY, type YmComponent } from '@/lib/yaumiyahScreen'
import { useYaumiyahStore } from '@/stores/yaumiyahScreen'
import type { CycleRow, YaumiyahSummary } from '@/types/fase5'

/**
 * P4 Rekap pekanan (FR-YMY-01, FR-RPT-01, FR-RPT-06; BR-19).
 *
 * - Navigasi pekan ‹ › memilih siklus dari GET /cycles.
 * - Kartu ringkasan hijau menampilkan persentase kepatuhan + "24 / 35 · Shalat berjamaah".
 * - Rincian komponen dengan progress bar; komponen tanpa target dinilai "—"
 *   (BR-10, bukan 0%).
 * - Siklus yang belum berakhir berlabel "Sementara" sampai ditutup mentoring.
 */
const yaumiyah = useYaumiyahStore()

const cycles = ref<CycleRow[]>([])
const index = ref(0)
const summary = ref<YaumiyahSummary | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)

const current = computed<CycleRow | null>(() => cycles.value[index.value] ?? null)

const canPrev = computed(() => index.value < cycles.value.length - 1)
const canNext = computed(() => index.value > 0)

const rangeLabel = computed(() => {
  const row = current.value ?? summary.value?.cycle ?? null
  if (!row) return 'Pekan mentoring'
  return `Pekan mentoring · ${formatRange(row.start_date, row.end_date)}`
})

const components = computed(() => {
  if (!summary.value) return []
  return Object.entries(summary.value.components).map(([key, item]) => {
    const def = YMY_BY_KEY[key as YmComponent]
    return {
      key,
      label: def ? def.label : item.label,
      realization: item.realization,
      target: item.adjusted_target,
      assessed: item.assessed,
      percent: compliance(item.realization, item.adjusted_target),
    }
  })
})

const overall = computed(() => {
  if (!summary.value) return null
  let realization = 0
  let target = 0
  for (const item of Object.values(summary.value.components)) {
    if (!item.assessed) continue
    realization += item.realization
    target += item.adjusted_target
  }
  if (target <= 0) return null
  return {
    percent: Math.round((realization / target) * 100),
    realization: Math.round(realization * 10) / 10,
    target: Math.round(target * 10) / 10,
    label: YMY_BY_KEY.jamaah.label,
    jamaah: summary.value.components.jamaah ?? null,
  }
})

function formatNumber(value: number): string {
  return Number.isInteger(value) ? String(value) : value.toFixed(1)
}

async function loadCycle(): Promise<void> {
  loading.value = true
  error.value = null
  const row = current.value
  try {
    const response = await yaumiyahApi.summary(row ? { from: row.start_date, to: row.end_date } : {})
    summary.value = response.data
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat rekap.'
    summary.value = null
  } finally {
    loading.value = false
  }
}

async function move(delta: number): Promise<void> {
  const next = index.value + delta
  if (next < 0 || next >= cycles.value.length) return
  index.value = next
  await loadCycle()
}

onMounted(async () => {
  try {
    yaumiyah.refreshToday()
    const response = await cyclesApi.list()
    cycles.value = response.data
    // Siklus berjalan di indeks terakhir (end_date paling baru).
    index.value = Math.max(0, cycles.value.length - 1)
    await loadCycle()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat siklus.'
    loading.value = false
  }
})
</script>

<template>
  <section class="page rekap">
    <h1>Rekap pekanan</h1>

    <div class="rekap__nav row row--between">
      <button
        type="button"
        class="rekap__arrow"
        aria-label="Pekan sebelumnya"
        :disabled="!canPrev || loading"
        @click="move(-1)"
      >
        ‹
      </button>
      <span class="rekap__range">{{ rangeLabel }}</span>
      <button
        type="button"
        class="rekap__arrow"
        aria-label="Pekan berikutnya"
        :disabled="!canNext || loading"
        @click="move(1)"
      >
        ›
      </button>
    </div>

    <p class="tiny">Siklus 7 hari · berakhir saat mentoring.</p>

    <StateBlock v-if="loading" state="loading" :skeleton-rows="4" title="Memuat rekap" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="loadCycle"
    />

    <StateBlock
      v-else-if="!summary"
      state="empty"
      message="Belum ada siklus yang bisa direkap."
    />

    <template v-else>
      <div class="card card--accent rekap__summary">
        <p class="rekap__summary-label">Kepatuhan pekan ini</p>
        <p class="rekap__summary-value">{{ overall ? `${overall.percent}%` : '—' }}</p>
        <p class="rekap__summary-sub">
          <template v-if="overall">
            {{ formatNumber(overall.realization) }} / {{ formatNumber(overall.target) }} ·
            {{ overall.label }}
          </template>
          <template v-else>Belum ada komponen yang dinilai.</template>
        </p>
        <span class="rekap__badge">{{ summary.status_label }}</span>
      </div>

      <div class="card card--flat">
        <div class="list-row">
          <span class="card__label">Rincian komponen</span>
          <span class="tiny">target / realisasi</span>
        </div>
        <div v-for="item in components" :key="item.key" class="rekap__row">
          <div class="row row--between row--nowrap">
            <span class="card__title">{{ item.label }}</span>
            <span class="rekap__pct">
              {{ item.assessed ? `${formatNumber(item.realization)} / ${formatNumber(item.target)} · ${item.percent}%` : '—' }}
            </span>
          </div>
          <div
            v-if="item.assessed && item.percent !== null"
            class="progress"
            role="progressbar"
            :aria-valuenow="item.percent"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-label="`Kepatuhan ${item.label}`"
          >
            <div class="progress__value" :style="{ width: `${Math.min(100, item.percent)}%` }" />
          </div>
        </div>
      </div>

      <div class="card row row--between rekap__stats">
        <div>
          <p class="card__label">Hari terisi</p>
          <p class="strong">{{ summary.filled_days }} / {{ summary.eligible_days }}</p>
        </div>
        <div>
          <p class="card__label">Hari halangan</p>
          <p class="strong">{{ summary.halangan_days }}</p>
        </div>
        <div v-if="yaumiyah.stats">
          <p class="card__label">Streak</p>
          <p class="strong">{{ yaumiyah.stats.streak }} hari</p>
        </div>
      </div>

      <p class="tiny">
        Laporan ini bersifat pribadi (FR-YMY-04) dan mengikuti aturan BR-19: periode
        lama tidak berubah walau target direvisi.
      </p>

      <RouterLink class="btn btn--secondary btn--block" :to="{ name: 'target' }">
        Atur target pekanan
      </RouterLink>
    </template>
  </section>
</template>

<style scoped>
.rekap__nav {
  gap: 0.75rem;
}

.rekap__arrow {
  width: 40px;
  height: 40px;
  border: 1px solid var(--surface-card-border);
  border-radius: 50%;
  background: var(--surface-card);
  color: var(--text-primary);
  font-size: 18px;
  font-weight: 600;
  line-height: 1;
}

.rekap__arrow:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.rekap__range {
  flex: 1 1 auto;
  text-align: center;
  font-size: var(--font-size-small);
  font-weight: 600;
}

.rekap__summary {
  position: relative;
  overflow: hidden;
}

.rekap__summary-label {
  font-size: var(--font-size-small);
  font-weight: 500;
  color: var(--text-on-accent-muted);
}

.rekap__summary-value {
  font-size: 36px;
  font-weight: 700;
  line-height: 1.1;
  color: #ffffff;
}

.rekap__summary-sub {
  font-size: var(--font-size-tiny);
  font-weight: 500;
  color: #d7efe6;
  margin-top: 0.25rem;
}

.rekap__badge {
  position: absolute;
  top: 0.875rem;
  right: 1rem;
  display: inline-flex;
  align-items: center;
  min-height: 24px;
  padding: 0 0.75rem;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.16);
  color: #ffffff;
  font-size: 10px;
  font-weight: 700;
}

.rekap__row {
  padding: 0.875rem 1rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.rekap__pct {
  font-size: var(--font-size-small);
  font-weight: 700;
  color: var(--accent-primary);
  white-space: nowrap;
}

.rekap__stats {
  gap: 1.5rem;
}
</style>
