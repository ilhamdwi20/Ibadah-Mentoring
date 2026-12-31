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

  it('never turns a rewind or invalid page count into a negative or zero value', () => {
    expect(normalizePages(-5)).toBe(1)
    expect(normalizePages(0)).toBe(1)
    expect(normalizePages('')).toBe(1)
    expect(normalizePages('abc')).toBe(1)
    expect(normalizePages(Number.NaN)).toBe(1)
    expect(normalizePages('3')).toBe(3)
    expect(normalizePages(2.9)).toBe(2)
    expect(normalizePages(100_000)).toBe(999)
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
