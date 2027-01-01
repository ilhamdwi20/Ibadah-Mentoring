import { describe, it, expect } from 'vitest'
import {
  componentForSession,
  componentLabel,
  newIdempotencyKey,
  normalizePages,
} from './yaumiyah'

describe('pembantu pintasan Yaumiyah (FR-QRN-07)', () => {
  it('maps sessions to Yaumiyah components', () => {
    expect(componentForSession('pagi')).toBe('matsurat_am')
    expect(componentForSession('petang')).toBe('matsurat_pm')
    expect(componentLabel('matsurat_am')).toBe("Al-Ma'tsurat pagi")
    expect(componentLabel('matsurat_pm')).toBe("Al-Ma'tsurat petang")
  })

  it('accepts only a whole page count between 1 and 999', () => {
    expect(normalizePages(-5)).toBeNull()
    expect(normalizePages(0)).toBeNull()
    expect(normalizePages('')).toBeNull()
    expect(normalizePages('abc')).toBeNull()
    expect(normalizePages(Number.NaN)).toBeNull()
    expect(normalizePages(2.9)).toBeNull()
    expect(normalizePages(100_000)).toBeNull()
    expect(normalizePages('3')).toBe(3)
    expect(normalizePages(' 12 ')).toBe(12)
    expect(normalizePages(999)).toBe(999)
  })

  it('builds a stable idempotency key within the server allowed format', () => {
    const key = newIdempotencyKey('2026-12-31', 'pagi', 'AbC123')

    expect(key).toBe('qrn07-20261231-pagi-AbC123')
    expect(key).toMatch(/^[A-Za-z0-9._:-]{1,64}$/)
    expect(newIdempotencyKey('2026-12-31', 'petang', 'x'.repeat(100)).length).toBeLessThanOrEqual(64)
  })

  it('generates a non-empty key even without external entropy', () => {
    const key = newIdempotencyKey('2026-12-31', 'petang')

    expect(key).toMatch(/^qrn07-20261231-petang-[A-Za-z0-9]+$/)
    expect(key.length).toBeLessThanOrEqual(64)
  })
})
