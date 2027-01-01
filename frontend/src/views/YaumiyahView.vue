<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { addDaysString } from '@/lib/yaumiyahScreen'
import { useYaumiyahStore } from '@/stores/yaumiyahScreen'
import { useAuthStore } from '@/stores/auth'
import { YMY_COMPONENTS, type YmComponentDef } from '@/lib/yaumiyahScreen'
import { yaumiyahApi } from '@/api/yaumiyah'
import { formatDayLabel } from '@/lib/dayLabel'
import { ApiError } from '@/api/client'

/**
 * P3 Yaumiyah harian / P16 yaumiyah saat halangan (FR-YMY-01, 02, 05).
 *
 * - Segmented Hari ini / Kemarin (kemarin dapat diisi sampai pukul 23.59).
 * - Kartu komponen dengan tombol − / + bulat 32px dan hitungan "3 / 5".
 * - Saat tanggal halangan: kartu "Mode halangan aktif" dan komponen
 *   dikecualikan (chip "Dikecualikan") tanpa tombol.
 * - Tanggal terkunci (H+1 lewat) memakai state "Terkunci" dari S1.
 */
const auth = useAuthStore()
const yaumiyah = useYaumiyahStore()

const initialError = ref<string | null>(null)
const halanganSaving = ref(false)
const showHalanganForm = ref(false)
const halanganStart = ref(yaumiyah.today)
const halanganEnd = ref('')

const greetingDate = computed(() => formatDayLabel(yaumiyah.date))

const yesterday = computed(() => addDaysString(yaumiyah.today, -1))

const dayOptions = computed(() => [
  { key: 'today' as const, label: 'Hari ini', date: yaumiyah.today },
  { key: 'yesterday' as const, label: 'Kemarin', date: yesterday.value },
])

const activeDay = computed<'today' | 'yesterday'>(() =>
  yaumiyah.date === yaumiyah.today ? 'today' : 'yesterday',
)

const components = YMY_COMPONENTS

const activeHalangan = computed(() =>
  yaumiyah.halangan.find((period) => {
    const open = period.end_date === null || period.end_date >= yaumiyah.date
    return period.start_date <= yaumiyah.date && open
  }) ?? null,
)

const halanganSinceLabel = computed(() =>
  activeHalangan.value ? formatDayLabel(activeHalangan.value.start_date) : '',
)

const visibleComponents = computed(() =>
  components.filter((def) => def.kind !== 'pages'),
)

const tilawahDef = components.find((def) => def.key === 'tilawah') as YmComponentDef

onMounted(async () => {
  yaumiyah.refreshToday()
  await Promise.all([yaumiyah.loadLog(), yaumiyah.loadTargets(), yaumiyah.loadHalangan()])
})

watch(
  () => yaumiyah.date,
  () => undefined,
)

async function switchDay(key: 'today' | 'yesterday'): Promise<void> {
  const target = key === 'today' ? yaumiyah.today : yesterday.value
  if (target === yaumiyah.date) return
  await yaumiyah.setDate(target)
}

function isExcluded(def: YmComponentDef): boolean {
  return yaumiyah.excluded.includes(def.key)
}

function targetFor(def: YmComponentDef): number {
  if (def.kind === 'pages') return yaumiyah.targetFor('tilawah') || 1
  return yaumiyah.targetFor(def.key) || (def.kind === 'boolean' ? 1 : def.kind === 'count' ? 5 : 1)
}

function currentValue(def: YmComponentDef): number | null {
  return yaumiyah.valueFor(def.key)
}

function isEditable(def: YmComponentDef): boolean {
  if (yaumiyah.saving) return false
  if (!yaumiyah.editable) return false
  if (isExcluded(def)) return false
  return true
}

async function increment(def: YmComponentDef): Promise<void> {
  if (!isEditable(def)) return
  const value = currentValue(def)
  const base = value ?? 0
  const next = def.kind === 'count' ? Math.min(5, base + 1) : 1
  if (next === value) return
  await yaumiyah.setValue(def.key, next)
}

async function decrement(def: YmComponentDef): Promise<void> {
  if (!isEditable(def)) return
  const value = currentValue(def)
  if (value === null || value === 0) return
  const next = def.kind === 'count' ? (value <= 1 ? null : value - 1) : null
  await yaumiyah.setValue(def.key, next)
}

function statusLabel(def: YmComponentDef, value: number | null): string {
  if (def.kind === 'boolean') {
    if (value === null) return 'Belum diisi'
    return value >= 1 ? 'Sudah' : 'Belum'
  }
  return `${value ?? 0} / ${targetFor(def)}`
}

async function submitHalangan(): Promise<void> {
  initialError.value = null
  halanganSaving.value = true
  try {
    const payload: { start_date: string; end_date?: string | null } = {
      start_date: halanganStart.value,
    }
    if (halanganEnd.value) payload.end_date = halanganEnd.value
    const response = await yaumiyahApi.createHalangan(payload)
    yaumiyah.halangan = [...yaumiyah.halangan, response.data]
    showHalanganForm.value = false
    await yaumiyah.loadLog()
  } catch (caught) {
    initialError.value = caught instanceof ApiError ? caught.message : 'Gagal menyimpan halangan.'
  } finally {
    halanganSaving.value = false
  }
}

async function endHalangan(): Promise<void> {
  if (!activeHalangan.value) return
  halanganSaving.value = true
  initialError.value = null
  try {
    await yaumiyahApi.updateHalangan(activeHalangan.value.id, {
      end_date: yesterday.value < activeHalangan.value.start_date ? null : yesterday.value,
    })
    await yaumiyah.loadHalangan()
    await yaumiyah.loadLog()
  } catch (caught) {
    initialError.value = caught instanceof ApiError ? caught.message : 'Gagal mengakhiri halangan.'
  } finally {
    halanganSaving.value = false
  }
}

const canAddHalangan = computed(() => auth.consents?.halangan === true && auth.user?.gender === 'P')
</script>

<template>
  <section class="page yaumiyah">
    <div class="page-head">
      <div>
        <h1>Yaumiyah</h1>
        <p class="page-head__sub">
          {{ greetingDate }}
        </p>
      </div>
    </div>

    <div class="segmented" role="group" aria-label="Pilih hari">
      <button
        v-for="option in dayOptions"
        :key="option.key"
        type="button"
        class="segmented__item"
        :aria-pressed="activeDay === option.key"
        :disabled="yaumiyah.loading"
        @click="switchDay(option.key)"
      >
        {{ option.label }}
      </button>
    </div>

    <p class="tiny">Kemarin dapat diisi sampai pukul 23.59.</p>

    <p v-if="initialError" class="notice notice--error" role="alert">{{ initialError }}</p>

    <StateBlock
      v-if="yaumiyah.loading"
      state="loading"
      :skeleton-rows="5"
      title="Memuat yaumiyah"
    />

    <StateBlock
      v-else-if="yaumiyah.error"
      state="error"
      :message="yaumiyah.error"
      action-label="Coba lagi"
      @action="yaumiyah.loadLog()"
    />

    <template v-else>
      <!-- Mode halangan (P16) -->
      <div v-if="yaumiyah.isHalangan" class="card card--warning stack--tight">
        <div class="row">
          <span class="halangan-icon" aria-hidden="true">☾</span>
          <div>
            <p class="card__title">Mode halangan aktif</p>
            <p class="tiny">
              Sejak {{ halanganSinceLabel }} · ibadah hari ini tidak dihitung.
            </p>
          </div>
        </div>
        <div class="row">
          <button
            v-if="activeHalangan"
            type="button"
            class="btn btn--sm"
            :disabled="halanganSaving"
            @click="endHalangan"
          >
            Akhiri halangan
          </button>
          <button
            type="button"
            class="btn btn--sm btn--secondary"
            :disabled="halanganSaving"
            @click="showHalanganForm = !showHalanganForm"
          >
            Ubah tanggal
          </button>
        </div>

        <div v-if="showHalanganForm" class="stack--tight">
          <label class="label" for="halangan-start">Tanggal mulai</label>
          <input
            id="halangan-start"
            v-model="halanganStart"
            class="field"
            type="date"
            :max="yaumiyah.today"
          />
          <label class="label" for="halangan-end">Tanggal selesai (kosongkan bila belum tahu)</label>
          <input
            id="halangan-end"
            v-model="halanganEnd"
            class="field"
            type="date"
            :min="halanganStart"
            :max="yaumiyah.today"
          />
          <button
            type="button"
            class="btn btn--sm btn--block"
            :disabled="halanganSaving"
            @click="submitHalangan"
          >
            Simpan tanggal
          </button>
        </div>
      </div>

      <div v-else class="card card--soft row">
        <span class="halangan-icon halangan-icon--soft" aria-hidden="true">ⓘ</span>
        <p class="small">
          Amalan wajib tidak perlu diisi selama mode halangan aktif.
        </p>
      </div>

      <p v-if="yaumiyah.isHalangan" class="section-label" style="margin-top: 0.5rem">
        Amalan dikecualikan
      </p>

      <!-- Komponen -->
      <div class="card card--flat yaumiyah__list">
        <div v-for="def in visibleComponents" :key="def.key" class="list-row yaumiyah__row">
          <div class="yaumiyah__label">
            <p class="card__title" :class="{ 'yaumiyah__title--muted': isExcluded(def) }">
              {{ def.label }}
            </p>
            <p class="tiny">
              {{ def.kind === 'count' ? `wajib · target ${targetFor(def)}` : def.kind === 'boolean' ? 'harian' : 'halaman' }}
            </p>
          </div>

          <span v-if="isExcluded(def)" class="chip chip--soft">Dikecualikan</span>

          <template v-else-if="def.kind === 'boolean'">
            <div class="yaumiyah__boolean row">
              <span class="yaumiyah__state">{{ statusLabel(def, currentValue(def)) }}</span>
              <button
                type="button"
                class="btn-round"
                :aria-label="`Tandai ${def.label} ${currentValue(def) === 1 ? 'belum' : 'sudah'}`"
                :disabled="!isEditable(def) || currentValue(def) === 1"
                @click="increment(def)"
              >
                ✓
              </button>
            </div>
          </template>

          <div v-else class="yaumiyah__counter row">
            <button
              type="button"
              class="btn-round"
              :aria-label="`Kurangi ${def.label}`"
              :disabled="!isEditable(def) || currentValue(def) === null"
              @click="decrement(def)"
            >
              −
            </button>
            <span class="yaumiyah__count">{{ statusLabel(def, currentValue(def)) }}</span>
            <button
              type="button"
              class="btn-round"
              :aria-label="`Tambah ${def.label}`"
              :disabled="!isEditable(def) || currentValue(def) === 5"
              @click="increment(def)"
            >
              +
            </button>
          </div>
        </div>

        <!-- Tilawah (halaman) -->
        <div class="list-row yaumiyah__row">
          <div class="yaumiyah__label">
            <p class="card__title" :class="{ 'yaumiyah__title--muted': isExcluded(tilawahDef) }">
              {{ tilawahDef.label }}
            </p>
            <p class="tiny">dari catatan tilawah</p>
          </div>
          <span v-if="isExcluded(tilawahDef)" class="chip chip--soft">Dikecualikan</span>
          <span v-else class="yaumiyah__count">{{ yaumiyah.tilawahPages }} halaman</span>
        </div>
      </div>

      <StateBlock
        v-if="!yaumiyah.editable"
        state="locked"
        hint="H+1 terlewat"
        message="Tanggal ini sudah lewat batas pengisian (H+1) dan tidak bisa diubah."
      />

      <RouterLink class="btn btn--secondary btn--block" :to="{ name: 'rekap' }">
        Lihat rekap pekanan
      </RouterLink>

      <RouterLink class="btn btn--ghost btn--sm btn--block" :to="{ name: 'target' }">
        Atur target pekanan
      </RouterLink>

      <button
        v-if="!yaumiyah.isHalangan && canAddHalangan"
        type="button"
        class="btn btn--ghost btn--sm btn--block"
        @click="showHalanganForm = !showHalanganForm"
      >
        {{ showHalanganForm ? 'Tutup form halangan' : 'Catat mode halangan' }}
      </button>

      <div v-if="showHalanganForm && !yaumiyah.isHalangan" class="card stack--tight">
        <label class="label" for="halangan-start-2">Tanggal mulai</label>
        <input id="halangan-start-2" v-model="halanganStart" class="field" type="date" :max="yaumiyah.today" />
        <label class="label" for="halangan-end-2">Tanggal selesai (opsional)</label>
        <input id="halangan-end-2" v-model="halanganEnd" class="field" type="date" :min="halanganStart" :max="yaumiyah.today" />
        <p class="tiny">Hanya terlihat oleh Anda dan pembina.</p>
        <button
          type="button"
          class="btn btn--block"
          :disabled="halanganSaving"
          @click="submitHalangan"
        >
          Simpan halangan
        </button>
      </div>
    </template>
  </section>
</template>

<style scoped>
.yaumiyah__list {
  padding: 0;
}

.yaumiyah__row {
  min-height: 72px;
}

.yaumiyah__label {
  flex: 1 1 auto;
  min-width: 0;
}

.yaumiyah__title--muted {
  color: var(--text-tertiary);
}

.yaumiyah__counter {
  flex: 0 0 auto;
  gap: 0.625rem;
}

.yaumiyah__count {
  min-width: 3.25rem;
  text-align: center;
  font-size: 14px;
  font-weight: 700;
  color: var(--text-primary);
}

.yaumiyah__boolean {
  gap: 0.625rem;
}

.yaumiyah__state {
  font-size: var(--font-size-tiny);
  font-weight: 600;
  color: var(--text-secondary);
}

.halangan-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  border-radius: 50%;
  background: var(--surface-card);
  color: var(--warning-text);
  font-size: 18px;
  flex: 0 0 auto;
}

.halangan-icon--soft {
  background: var(--accent-soft);
  color: var(--accent-link);
}
</style>
