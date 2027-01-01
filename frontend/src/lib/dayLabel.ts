/**
 * Pembantu label tanggal berbahasa Indonesia untuk layar Fase 5.
 * Contoh keluaran: "Ahad, 27 Des 2026", "27 Des 2026", "21–27 Des 2026".
 */
const HARI = ['Ahad', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu']
const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des']

function parse(date: string): { y: number; m: number; d: number; weekday: number } | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date)
  if (!match) return null
  const y = Number(match[1])
  const m = Number(match[2])
  const d = Number(match[3])
  const weekday = new Date(Date.UTC(y, m - 1, d)).getUTCDay()
  return { y, m, d, weekday }
}

export function formatDateShort(date: string): string {
  const parts = parse(date)
  if (!parts) return date
  return `${parts.d} ${BULAN[parts.m - 1] ?? '?'} ${parts.y}`
}

export function formatDayLabel(date: string): string {
  const parts = parse(date)
  if (!parts) return date
  return `${HARI[parts.weekday]}, ${formatDateShort(date)}`
}

export function formatRange(start: string, end: string): string {
  const a = parse(start)
  const b = parse(end)
  if (!a || !b) return `${start} – ${end}`
  if (a.y === b.y && a.m === b.m) {
    return `${a.d}–${b.d} ${BULAN[b.m - 1]} ${b.y}`
  }
  return `${formatDateShort(start)} – ${formatDateShort(end)}`
}

/** Jam lokal "19.30" dari string waktu "HH:mm[:ss]" atau "YYYY-MM-DD HH:mm:ss". */
export function formatClock(value: string | null | undefined): string {
  if (!value) return '—'
  const clock = /(\d{2}:\d{2})(?::\d{2})?/.exec(value)
  if (!clock) return value
  return clock[1].replace(':', '.')
}

/** Tanggal (YYYY-MM-DD) dari string datetime server. */
export function datePart(value: string | null | undefined): string {
  if (!value) return ''
  const match = /^(\d{4}-\d{2}-\d{2})/.exec(value)
  return match ? match[1] : value
}
