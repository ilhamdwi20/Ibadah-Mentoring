/**
 * Modul API Yaumiyah (FR-YMY-01..09).
 *
 * Semua endpoint hanya untuk peserta (data milik sendiri). Tanggal memakai
 * format YYYY-MM-DD; nilai komponen boolean 0/1, `jamaah` 0..5.
 */
import { api, type ApiMeta, type ApiSuccess } from '@/api/client'
import type {
  CycleRow,
  HalanganPeriod,
  TilawahEntry,
  YaumiyahLog,
  YaumiyahLogsMeta,
  YaumiyahStats,
  YaumiyahSummary,
  YaumiyahTargets,
} from '@/types/fase5'

export interface YaumiyahLogsResult {
  data: YaumiyahLog[]
  meta: YaumiyahLogsMeta
}

export const yaumiyahApi = {
  targets(): Promise<ApiSuccess<YaumiyahTargets>> {
    return api.get<YaumiyahTargets>('/yaumiyah/targets')
  },

  updateTargets(targets: Record<string, number>): Promise<ApiSuccess<YaumiyahTargets>> {
    return api.put<YaumiyahTargets>('/yaumiyah/targets', { targets })
  },

  async logs(query: { date?: string; from?: string; to?: string } = {}): Promise<YaumiyahLogsResult> {
    const response = await api.get<YaumiyahLog[]>('/yaumiyah/logs', query)
    return { data: response.data, meta: (response.meta ?? {}) as YaumiyahLogsMeta }
  },

  patchLog(
    date: string,
    payload: { row_version: number } & Record<string, number | null>,
  ): Promise<ApiSuccess<YaumiyahLog>> {
    return api.patch<YaumiyahLog>(`/yaumiyah/logs/${date}`, payload)
  },

  addTilawah(payload: { log_date: string; pages: number; idempotency_key: string }): Promise<ApiSuccess<unknown>> {
    return api.post<unknown>('/yaumiyah/tilawah', payload)
  },

  deleteTilawah(id: number): Promise<ApiSuccess<unknown>> {
    return api.delete<unknown>(`/yaumiyah/tilawah/${id}`)
  },

  halanganList(): Promise<ApiSuccess<HalanganPeriod[]>> {
    return api.get<HalanganPeriod[]>('/yaumiyah/halangan')
  },

  createHalangan(payload: { start_date: string; end_date?: string | null }): Promise<ApiSuccess<HalanganPeriod>> {
    return api.post<HalanganPeriod>('/yaumiyah/halangan', payload)
  },

  updateHalangan(
    id: number,
    payload: { start_date?: string; end_date?: string | null },
  ): Promise<ApiSuccess<HalanganPeriod>> {
    return api.patch<HalanganPeriod>(`/yaumiyah/halangan/${id}`, payload)
  },

  deleteHalangan(id: number): Promise<ApiSuccess<unknown>> {
    return api.delete<unknown>(`/yaumiyah/halangan/${id}`)
  },

  summary(query: { from?: string; to?: string } = {}): Promise<ApiSuccess<YaumiyahSummary>> {
    return api.get<YaumiyahSummary>('/yaumiyah/summary', query)
  },

  stats(): Promise<ApiSuccess<YaumiyahStats>> {
    return api.get<YaumiyahStats>('/yaumiyah/stats')
  },
}

export interface CycleListResult {
  data: CycleRow[]
  meta: ApiMeta
}

export const cyclesApi = {
  async list(groupId?: number): Promise<CycleListResult> {
    const response = await api.get<CycleRow[]>('/cycles', groupId ? { group_id: groupId } : undefined)
    return { data: response.data, meta: response.meta ?? {} }
  },
}

export type { TilawahEntry }
