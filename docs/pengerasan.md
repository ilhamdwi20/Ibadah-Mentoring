# Catatan pengerasan (Fase 5)

Hasil pengujian NFR-01, NFR-02, dan NFR-08 di lingkungan lokal. Dokumen ini
mencatat apa yang sudah diuji, dengan alat apa, dan apa yang masih terbuka.
Bukan pengganti uji beban di lingkungan staging.

## Lingkungan

- Windows 11, PHP 8.3.30 CLI (`php spark serve`, **satu worker**), MySQL 8.4.3.
- Database terpisah `ibadah_mentoring_loadtest` (tidak menyentuh data
  `ibadah_mentoring`): 120 peserta `beban001..beban120`, 1 pembina
  `pembina.beban`, 1 kelompok, sesi OPEN.
- Klien: Node 22 `fetch`, loopback. Latensi jaringan tidak disuntikkan;
  RTT simulasi 100 ms ditambahkan pada angka loopback (2 x 100 ms untuk
  bolak-balik).

## NFR-01 - p95 < 500 ms (scan QR)

Diukur **berurutan** (satu permintaan pada satu waktu) agar antrean single
worker tidak ikut terukur; 60 scan baru ke sesi OPEN:

| Metrik | Loopback | + RTT simulasi 100 ms |
| --- | --- | --- |
| p50 | 159 ms | 359 ms |
| p95 | 173 ms | 373 ms |
| p99 | 179 ms | 379 ms |
| max | 179 ms | 379 ms |

**Status: lulus** (p95 373 ms < 500 ms). Catatan: ini biaya server murni;
angka produksi harus diukur ulang di staging dengan latensi nyata.

## NFR-02 - 100 scan dalam 30 detik tanpa gagal

100 akun berbeda, 5 gelombang x 20 permintaan serentak, QR diambil ulang per
gelombang (QR berganti tiap 5 detik, BR-07; server menerima bucket aktif + -1):

| Metrik | Nilai |
| --- | --- |
| Permintaan | 100 |
| Berhasil (200) | 100 |
| Gagal | 0 |
| Waktu total (permintaan pertama s.d. terakhir) | 23,7 detik |

**Status: lulus** pada server single-worker lokal. Gelombang serentak 20
membuat latensi per permintaan naik (p95 ~3,0 detik) karena serialisasi PHP
CLI; angka itu bukan batas NFR-01 dan tidak dipakai untuk menilai NFR-01.

## Mengapa 100 akun

SEC-09 membatasi `POST /mentoring/scan` 10 permintaan per menit **per akun**
(bukan per IP). Uji 100 scan karena itu memakai 100 akun berbeda; batas per
akun tetap berlaku dan tidak dilonggarkan untuk pengujian. Peserta yang sama
memindai ulang dalam 1 menit akan mendapat `429 TOO_MANY_ATTEMPTS`.

## NFR-08 - WCAG 2.2 AA (otomatis, sebagian)

Audit Playwright (Chromium 390x844) pada 26 rute setelah perbaikan:

- Target sentuh minimal 24x24 px (2.5.8): tidak ada pelanggaran.
- Nama aksesibel pada tombol, tautan, input, select, textarea: tidak ada yang
  kosong.
- `img` tanpa `alt`: 0.
- Satu `h1` per layar (termasuk halaman tidak ditemukan).
- `:focus-visible` 2 px, kontras palet mengikuti token Figma.

Yang belum diuji: pembaca layar nyata (NVDA/VoiceOver), urutan fokus papan
ketik penuh, zoom 200%, teks 200%, dan kontras terukur per pasangan warna
dengan alat (mis. axe-core). Ini pekerjaan manual yang tersisa.

## NFR-06 / NFR-07

- Offline: bacaan Al-Qur'an dari IndexedDB `ihm_offline` sudah diverifikasi di
  browser (mode offline disimulasikan dengan memblokir `/api/**`).
- Perangkat nyata Android/iOS dan Safari iOS 16.4 belum diuji; hanya Chromium
  headless.

## Cara mengulang

Skrip ada di `C:\Users\iqbal\AppData\Local\Temp\opencode\ihm-audit` (di luar
repo): `loadtest-seed.mjs`, `loadtest-scan.mjs` (NFR-02),
`loadtest-nfr01.mjs` (NFR-01), `a11y-all.mjs` (NFR-08). Jalankan terhadap
`php spark serve --port 8081` dengan `.env` yang menunjuk
`ibadah_mentoring_loadtest`.
