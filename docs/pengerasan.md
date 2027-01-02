# Catatan pengerasan (Fase 5)

Hasil pengujian NFR-01, NFR-02, dan NFR-08 di lingkungan lokal. Dokumen ini
mencatat apa yang sudah diuji, dengan alat apa, dan apa yang masih terbuka.
Bukan pengganti uji beban di lingkungan staging.

Catatan revisi PRD v1.2 (2 Jan 2027): fitur bacaan (Al-Qur'an, doa, dzikir,
Al-Ma'tsurat, tasbih) dihapus dari rancangan; hasil audit di bawah adalah
catatan implementasi sebelum revisi tersebut.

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

Audit Playwright headless (Chromium) pada 26 rute setelah perbaikan:

- Target sentuh minimal 24x24 px (2.5.8): tidak ada pelanggaran.
- Nama aksesibel pada tombol, tautan, input, select, textarea: tidak ada yang
  kosong.
- `img` tanpa `alt`: 0.
- Satu `h1` per layar (termasuk halaman tidak ditemukan).
- `:focus-visible` 2 px, kontras palet mengikuti token Figma.

### Kontras teks (1.4.3 AA) - terukur

`a11y-contrast.mjs` menghitung rasio kontras dari computed style (warna teks
vs latar efektif, menelusuri leluhur sampai latar tidak transparan) pada 24
rute x 2 tema (terang dan gelap), total 48 kombinasi rute-tema. Ambang 4,5:1
untuk teks normal dan 3:1 untuk teks besar (>= 24 px atau >= 18,66 px tebal).

| Kelompok | Sebelum perbaikan | Sesudah perbaikan |
| --- | --- | --- |
| Tamu (`/masuk`, `/privasi`, `/tidak-ada`) | 13 temuan | 0 |
| Peserta (15 rute) | 150 temuan | 0 |
| Admin (6 rute) | 47 temuan | 0 |

Temuan awal berasal dari token Figma yang belum memenuhi AA: teks sekunder
`#6c7b74` (4,45:1 di kartu putih; 4,09:1 di latar halaman), teks tersier
`#93a19a` (2,69:1), dan beberapa pasangan di mode gelap (aksen terang
`#3fa37f` dipakai sebagai teks di atas permukaan lembut, teks putih di atas
aksen terang, serta `--text-inverse` yang berbalik gelap di mode gelap).

Perbaikan yang dilakukan tanpa mengubah susunan visual Figma:

- Token: `--text-secondary` dan `--text-tertiary` mode terang menjadi
  `#5a6b63` (5,65:1 di putih, 5,20:1 di `#f4f6f3`, 4,96:1 di `#e7f3ed`);
  token baru `--text-on-accent` (teks di atas aksen solid; `#ffffff` di tema
  terang, `#06201a` di tema gelap), `--surface-accent` (kartu aksen tetap
  `#1b5741` di kedua tema), `--text-on-accent-surface` (`#ffffff`),
  `--text-on-accent-muted` (`#bfe3d5`), dan `--accent-on-dark` (teks/ikon
  aksen di atas permukaan lembut atau gelap; `#1b5741` terang, `#6fc9a6`
  gelap).
- Komponen dan layar: teks di atas aksen solid memakai `--text-on-accent`,
  teks aksen di permukaan lembut memakai `--accent-on-dark`, kartu kamera
  pindai dan kartu "Catat tilawah" memakai hijau gelap tetap `#1b5741`
  dengan teks `#ffffff`/`#bfe3d5`.
- Catatan aksesibilitas lain yang ikut diperbaiki: `.page-head` kini
  `flex-wrap: wrap` dan `.doa__translation` memakai `overflow-wrap: anywhere`
  agar URL panjang tidak memicu gulir horizontal.

### Reflow dan zoom (1.4.10, 1.4.4) - emulasi

`a11y-zoom.mjs` memeriksa 24 rute (tamu, peserta, admin):

- Reflow 1.4.10: viewport 320 x 640 (setara 1280 px pada zoom 400%):
  **0 masalah** (tidak ada gulir horizontal, tidak ada kontrol keluar layar).
- Zoom 200% 1.4.4: viewport 640 x 400 (1280 x 800 diperbesar 200%):
  **0 masalah**. Catatan: ini emulasi lewat ukuran viewport, bukan zoom menu
  peramban sungguhan; `viewport` meta tidak memblokir pinch-zoom.

Yang belum diuji (manual): pembaca layar nyata (NVDA/VoiceOver), urutan fokus
papan ketik penuh, dan zoom menu peramban sungguhan. Alat otomatis seperti
axe-core tidak dipasang; aturan yang dicakup skrip di atas adalah 1.4.3,
1.4.4, 1.4.10, 2.5.8, 4.1.2 (nama aksesibel), 1.1.1 (`alt`), dan 1.3.1 (`h1`).

## NFR-06 / NFR-07

- Offline: sebelum revisi PRD v1.2, bacaan Al-Qur'an dari IndexedDB
  `ihm_offline` sudah diverifikasi di browser (mode offline disimulasikan
  dengan memblokir `/api/**`). Pada rancangan v1.2 hanya jadwal sholat yang
  tersedia offline; pengujian ulang menunggu revisi kode.
- Perangkat nyata Android/iOS dan Safari iOS 16.4 belum diuji; hanya Chromium
  headless.

## Cara mengulang

Skrip ada di `C:\Users\iqbal\AppData\Local\Temp\opencode\ihm-audit` (di luar
repo): `loadtest-seed.mjs`, `loadtest-scan.mjs` (NFR-02),
`loadtest-nfr01.mjs` (NFR-01), `a11y-all.mjs`, `a11y-contrast.mjs` (NFR-08
kontras), dan `a11y-zoom.mjs` (NFR-08 reflow/zoom). Jalankan uji beban
terhadap `php spark serve --port 8081` dengan `.env` yang menunjuk
`ibadah_mentoring_loadtest`; audit a11y terhadap Vite dev server (`5173`) dan
backend `8080` dengan akun uji lokal. Laporan JSON ditulis oleh Node
(`contrast-report.json`, `zoom-report.json`) di folder yang sama.
