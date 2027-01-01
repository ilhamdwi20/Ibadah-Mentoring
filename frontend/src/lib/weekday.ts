/** Label hari ISO (Senin = 1 … Minggu = 7) untuk hari mentoring kelompok. */
export const WEEKDAYS: string[] = [
  'Senin',
  'Selasa',
  'Rabu',
  'Kamis',
  'Jumat',
  'Sabtu',
  'Minggu',
]

/** Label hari singkat untuk chip (Figma: "Sabtu", "Ahad"). */
export const WEEKDAYS_SHORT: string[] = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Ahd']

export function weekdayLabel(weekday: number): string {
  return WEEKDAYS[weekday - 1] ?? '-'
}

export function weekdayShortLabel(weekday: number): string {
  return WEEKDAYS_SHORT[weekday - 1] ?? '-'
}
