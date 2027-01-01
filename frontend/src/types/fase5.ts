/**
 * Tipe Fase 5: yaumiyah, mentoring, admin, dan pengaturan.
 * Bentuknya mengikuti docs/api-openapi.yaml (kontrak server).
 */
import type { ApiMeta } from '@/api/client'
import type { User } from './api'

/* -------------------------------------------------------------------------
 * Yaumiyah (FR-YMY-01..09)
 * ---------------------------------------------------------------------- */
export type YaumiyahComponent =
  | 'jamaah'
  | 'qiyam'
  | 'dhuha'
  | 'rawatib'
  | 'matsurat_am'
  | 'matsurat_pm'
  | 'fasting'
  | 'tilawah'

export const YAUMIYAH_COMPONENT_LABELS: Record<YaumiyahComponent, string> = {
  jamaah: 'Shalat berjamaah',
  qiyam: 'Qiyamul lail',
  dhuha: 'Dhuha',
  rawatib: 'Rawatib',
  matsurat_am: "Al-Ma'tsurat pagi",
  matsurat_pm: "Al-Ma'tsurat petang",
  fasting: 'Puasa sunnah',
  tilawah: 'Tilawah (halaman)',
}

/** Komponen yang disimpan pada baris log harian (bukan tilawah). */
export const YAUMIYAH_LOG_COMPONENTS: YaumiyahComponent[] = [
  'jamaah',
  'qiyam',
  'dhuha',
  'rawatib',
  'matsurat_am',
  'matsurat_pm',
  'fasting',
]

export interface YaumiyahLog {
  log_date: string
  row_version: number
  group_id_snapshot?: number
  jamaah: number | null
  qiyam: number | null
  dhuha: number | null
  rawatib: number | null
  matsurat_am: number | null
  matsurat_pm: number | null
  fasting: number | null
  /** Hanya ada bila tanggal adalah halangan. */
  excluded_components?: YaumiyahComponent[]
  /** True bila tanggal masih boleh diubah (H atau H-1). */
  editable?: boolean
  is_halangan?: boolean
  tilawah_pages?: number
  tilawah_entries?: Array<{ id: number; pages: number; source: string; created_at: string }>
}

export interface YaumiyahLogsMeta {
  from: string
  to: string
  [key: string]: unknown
}

export interface YaumiyahLogsPayload {
  data: YaumiyahLog[]
  meta?: YaumiyahLogsMeta
}

export interface YaumiyahTargets {
  group_id: number
  cycle: CycleRow
  next_cycle_start: string
  targets: Record<string, number>
  applied?: Record<string, { effective_cycle_start: string }>
}

export interface YaumiyahComponentStat {
  label: string
  achievement: number | null
  adjusted_target: number
  realization: number
  assessed: boolean
  days?: number
  target_chain?: unknown
}

export interface YaumiyahSummary {
  group_id: number
  cycle: CycleRow
  period_start: string
  period_end: string
  status_label: string
  eligible_days: number
  halangan_days: number
  filled_days: number
  components: Record<string, YaumiyahComponentStat>
}

export interface YaumiyahStats {
  as_of: string
  timezone: string
  cycle: CycleRow
  streak: number
  longest_streak: number
  eligible_days: number
  halangan_days: number
  filled_days: number
  tilawah_pages: number
}

export interface HalanganPeriod {
  id: number
  user_id?: number
  start_date: string
  end_date: string | null
  created_at?: string
  updated_at?: string
}

export interface CycleRow {
  id: number
  group_id: number
  group_name?: string
  start_date: string
  end_date: string
  is_transition: boolean
}

export interface TilawahEntry {
  id: number
  log_date: string
  pages: number
  source: string
  idempotency_key?: string
  created_at?: string
}

/* -------------------------------------------------------------------------
 * Mentoring (FR-MNT-01..14)
 * ---------------------------------------------------------------------- */
export type SessionStatus = 'scheduled' | 'cancelled' | 'closed'
export type SessionPhase =
  | 'scheduled'
  | 'open'
  | 'closed'
  | 'finalized'
  | 'cancelled'
  | 'upcoming'
  | 'active'
  | 'grace'
  | 'ended'
  | string

export interface MentoringSession {
  id: number
  group_id: number
  cycle_id: number | null
  title: string
  planned_date: string
  start_at: string
  end_at: string
  grace_end_at: string
  timezone: string
  status: SessionStatus
  phase: SessionPhase
  cancel_reason: string | null
  cancelled_at: string | null
  finalized_at: string | null
  speaker: string | null
  notes: string | null
  headcount: number | null
  created_at: string
  updated_at: string
}

export interface QrPayload {
  session_id: number
  payload: string
  expires_at: string
  seconds_left: number
}

export type AttendanceStatusValue = 'hadir' | 'izin' | 'sakit' | 'alpa' | 'belum'

export interface AttendanceRow {
  user_id: number
  name?: string
  username?: string
  status: AttendanceStatusValue
  is_late: boolean
  is_flagged: boolean
  reason?: string | null
  recorded_at?: string | null
  scanned_at?: string | null
  device_note?: string | null
  [key: string]: unknown
}

export interface AttendancesPayload {
  data: AttendanceRow[]
  meta?: ApiMeta & {
    session?: MentoringSession
    headcount_summary?: {
      headcount: number | null
      hadir_count: number
      difference: number | null
      headcount_label: string
    }
  }
}

export interface AttendanceReportRow {
  user_id: number
  name: string
  hadir: number
  izin: number
  sakit: number
  alpa: number
  terlambat: number
  sesi_closed: number
  percentage: number | null
  percentage_label: string
}

export interface AttendanceReport {
  group_id: number
  group_name: string
  period_type: 'cycle' | 'monthly' | 'yearly'
  period_start: string
  period_end: string
  status_label: string
  method: string
  generated_at: string
  sessions: number
  session_rows?: unknown[]
  rows: AttendanceReportRow[]
  snapshot_version?: number
}

/* -------------------------------------------------------------------------
 * Admin (FR-AUTH-01..09, FR-PRV-01..05)
 * ---------------------------------------------------------------------- */
export interface AdminUser extends User {
  group_name?: string | null
  is_active?: boolean
  last_login_at?: string | null
}

export interface CreatedUserPayload {
  user: User
  temporary_password: string
}

export interface GroupSummary {
  id: number
  name: string
  timezone: string
  mentoring_weekday: number
  created_at: string
  updated_at: string
  mentors?: Array<{ id: number; name: string; username?: string }>
  member_count?: number
  [key: string]: unknown
}

export interface AppSettingRow {
  key: string
  value: string | null
  effective_from: string
}

export interface PrivacyNoticeRow {
  id?: number
  version: string
  body?: string
  is_material?: boolean
  published_at?: string | null
  effective_from?: string | null
  [key: string]: unknown
}

export interface MyGroup extends GroupSummary {
  role_in_group?: string
}
