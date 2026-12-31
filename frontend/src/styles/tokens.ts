// Token desain mengikuti PRD Bab 10 "Gaya visual".
// Arahan PO: bersih, lapang, fokus pada isi. Hanya prinsip gayanya yang diambil;
// logo, ikon, gambar, dan font milik Apple tidak dipakai.

export const surface = {
  page: '#F5F5F7',
  card: '#FFFFFF',
  secondaryButton: '#E8E8ED',
  fieldBorder: '#D2D2D7',
} as const

export const text = {
  primary: '#1D1D1F',
  secondary: '#6E6E73',
  inverse: '#FFFFFF',
} as const

export const accent = {
  primary: '#0071E3',
  link: '#0066CC',
} as const

export const radius = {
  card: '18px',
  field: '12px',
  pill: '999px',
} as const

export const font = {
  family:
    '-apple-system, BlinkMacSystemFont, "Segoe UI", system-ui, Roboto, Arial, sans-serif',
  titleWeight: 700,
} as const

// Target sentuh minimal 44 x 44 px (PRD Bab 10).
export const touchTarget = '44px' as const

/**
 * Variabel CSS yang dipakai komponen. Ditulis sekali di sini agar angka di
 * atas menjadi satu-satunya sumber.
 */
export const cssVariables = `
:root {
  --surface-page: ${surface.page};
  --surface-card: ${surface.card};
  --surface-secondary-button: ${surface.secondaryButton};
  --surface-field-border: ${surface.fieldBorder};
  --text-primary: ${text.primary};
  --text-secondary: ${text.secondary};
  --text-inverse: ${text.inverse};
  --accent-primary: ${accent.primary};
  --accent-link: ${accent.link};
  --radius-card: ${radius.card};
  --radius-field: ${radius.field};
  --radius-pill: ${radius.pill};
  --font-family: ${font.family};
  --touch-target: ${touchTarget};
}
`
