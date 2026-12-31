/**
 * Tipe bersama. Mengikuti bentuk respons /api/v1 (docs/api-openapi.yaml).
 */

export type Role = 'user' | 'admin' | 'super_admin'

export type Gender = 'L' | 'P'

export type ConsentType = 'privacy' | 'halangan' | 'exact_percentage'

export interface User {
  id: number
  username: string
  name: string
  role: Role
  gender: Gender | null
  must_change_password: boolean
  pending_group_id: number | null
  planned_join_date: string | null
  deactivated_at: string | null
  created_at: string
  updated_at: string
}

export interface Consents {
  privacy: boolean
  halangan: boolean
  exact_percentage: boolean
}

export interface MePayload {
  user: User
  consents: Consents
  privacy_notice_version: string | null
  prayer_preference?: import('./ibadah').City | null
}

export interface Group {
  id: number
  name: string
  timezone: string
  mentoring_weekday: number
  created_at: string
  updated_at: string
}

export interface PrivacyNotice {
  version: string | null
  body: string | null
  is_material: boolean
  published_at: string | null
}

export interface LoginPayload {
  user: User
  expires_at: string
  token: string | null
}
