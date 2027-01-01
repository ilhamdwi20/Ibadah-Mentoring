import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { yaumiyahApi } from '@/api/yaumiyah'
import { ApiError } from '@/api/client'
import { addDays } from '@/lib/hijri'
import { YMY_COMPONENTS, type YmComponent } from '@/lib/yaumiyahScreen'
import type {
  HalanganPeriod,
  YaumiyahLog,
  YaumiyahLogsMeta,
  YaumiyahStats,
  YaumiyahSummary,
  YaumiyahTargets,
} from '@/types/fase5'

/**
 * Keadaan layar Yaumiyah (FR-YMY-01..09).
 *
 * - `date` adalah tanggal yang dipilih: hari ini atau kemarin saja
 *   (BR-04: pengisian H dan H-1, kemarin sampai pukul 23.59 waktu server).
 * - `row_version` dari server dikirim balik saat PATCH (optimistic
 *   concurrency); konflik 409 memuat ulang log terbaru.
 * - Komponen dikecualikan saat tanggal halangan (BR-04/B-06) tidak bisa
 *   diubah dan ditampilkan sebagai "Dikecualikan".
 */
export const useYaumiyahStore = defineStore('yaumiyah', () => {
  const today = ref<string>(currentLocalDate())
  const date = ref<string>(today.value)

  const log = ref<YaumiyahLog | null>(null)
  const meta = ref<YaumiyahLogsMeta>({ from: today.value, to: today.value })
  const loading = ref(false)
  const error = ref<string | null>(null)
  const saving = ref(false)

  const targets = ref<YaumiyahTargets | null>(null)
  const summary = ref<YaumiyahSummary | null>(null)
  const stats = ref<YaumiyahStats | null>(null)
  const halangan = ref<HalanganPeriod[]>([])

  /** Sisa nilai asli untuk rollback bila PATCH gagal. */
  const isYesterday = computed(() => date.value !== today.value)

  const excluded = computed<string[]>(() => {
    const list = log.value?.excluded_components ?? []
    return Array.isArray(list) ? list : []
  })

  const isHalangan = computed(() => log.value?.is_halangan === true || excluded.value.length > 0)

  const editable = computed(() => log.value?.editable !== false)

  const tilawahPages = computed<number>(() => {
    const value = log.value?.tilawah_pages
    return typeof value === 'number' ? value : 0
  })

  function currentLocalDate(): string {
    const now = new Date()
    const pad = (n: number): string => String(n).padStart(2, '0')
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
  }

  function refreshToday(): void {
    const next = currentLocalDate()
    if (next !== today.value) {
      const wasToday = date.value === today.value
      today.value = next
      if (wasToday) date.value = next
    }
  }

  function applyLogs(result: { data: YaumiyahLog[]; meta: YaumiyahLogsMeta }): void {
    meta.value = result.meta ?? {}
    const found = result.data.find((row) => row.log_date === date.value) ?? result.data[0] ?? null
    log.value = found ?? emptyLog(date.value)
  }

  function emptyLog(forDate: string): YaumiyahLog {
    return {
      log_date: forDate,
      row_version: 0,
      jamaah: null,
      qiyam: null,
      dhuha: null,
      rawatib: null,
      matsurat_am: null,
      matsurat_pm: null,
      fasting: null,
    }
  }

  function describe(caught: unknown): string {
    if (caught instanceof ApiError) {
      if (caught.code === 'STALE_ROW_VERSION' || caught.status === 409) {
        return 'Data sudah berubah di perangkat lain. Memuat ulang…'
      }
      if (caught.code === 'YAUMIYAH_LOCKED' || caught.code === 'LOCKED') {
        return 'Tanggal ini sudah lewat batas pengisian (H+1) dan tidak bisa diubah.'
      }
      if (caught.code === 'HALANGAN_COMPONENT_EXCLUDED') {
        return 'Komponen dikecualikan pada tanggal halangan.'
      }
      return caught.message
    }
    return 'Tidak dapat terhubung ke server.'
  }

  async function loadLog(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      const result = await yaumiyahApi.logs({ date: date.value })
      applyLogs(result)
    } catch (caught) {
      error.value = describe(caught)
      log.value = null
    } finally {
      loading.value = false
    }
  }

  async function loadTargets(): Promise<void> {
    try {
      const response = await yaumiyahApi.targets()
      targets.value = response.data
    } catch {
      targets.value = null
    }
  }

  async function loadSummary(range: { from?: string; to?: string } = {}): Promise<void> {
    const response = await yaumiyahApi.summary(range)
    summary.value = response.data
  }

  async function loadStats(): Promise<void> {
    try {
      const response = await yaumiyahApi.stats()
      stats.value = response.data
    } catch {
      stats.value = null
    }
  }

  async function loadHalangan(): Promise<void> {
    try {
      const response = await yaumiyahApi.halanganList()
      halangan.value = response.data
    } catch {
      halangan.value = []
    }
  }

  async function setDate(next: string): Promise<void> {
    date.value = next === today.value ? today.value : next === addDays(today.value, -1) ? next : today.value
    await loadLog()
  }

  /** Target per komponen untuk tanggal yang dipilih (harian). */
  function targetFor(component: YmComponent): number {
    if (component === 'jamaah') return 5
    const raw = targets.value?.targets?.[component]
    if (typeof raw === 'number') return raw
    return component === 'tilawah' ? 0 : 0
  }

  function valueFor(component: YmComponent): number | null {
    if (component === 'tilawah') return tilawahPages.value
    const raw = log.value?.[component as keyof YaumiyahLog]
    return typeof raw === 'number' ? raw : null
  }

  /** Simpan perubahan satu komponen (optimistic + rollback). */
  async function setValue(component: YmComponent, value: number | null): Promise<void> {
    if (!log.value || saving.value) return
    if (excluded.value.includes(component)) return
    if (component === 'tilawah') return

    const previous = log.value[component as keyof YaumiyahLog] as number | null
    const currentVersion = log.value.row_version
    const next = { ...log.value, [component]: value } as YaumiyahLog
    log.value = next
    saving.value = true
    error.value = null

    try {
      const response = await yaumiyahApi.patchLog(date.value, {
        row_version: currentVersion,
        [component]: value,
      })
      log.value = response.data
    } catch (caught) {
      // Rollback lalu muat ulang agar versi baris selaras dengan server.
      log.value = { ...log.value, [component]: previous } as YaumiyahLog
      error.value = describe(caught)
      if (caught instanceof ApiError && (caught.status === 409 || caught.code === 'STALE_ROW_VERSION')) {
        await loadLog()
      }
    } finally {
      saving.value = false
    }
  }

  function reset(): void {
    log.value = null
    meta.value = { from: today.value, to: today.value }
    targets.value = null
    summary.value = null
    stats.value = null
    halangan.value = []
    error.value = null
    date.value = today.value
  }

  return {
    today,
    date,
    log,
    meta,
    loading,
    error,
    saving,
    targets,
    summary,
    stats,
    halangan,
    isYesterday,
    excluded,
    isHalangan,
    editable,
    tilawahPages,
    refreshToday,
    loadLog,
    loadTargets,
    loadSummary,
    loadStats,
    loadHalangan,
    setDate,
    targetFor,
    valueFor,
    setValue,
    reset,
    components: YMY_COMPONENTS,
  }
})
