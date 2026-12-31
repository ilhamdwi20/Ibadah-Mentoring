# Riwayat perubahan

Format mengikuti [Keep a Changelog](https://keepachangelog.com/id/1.1.0/),
penomoran versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [Belum dirilis]

## [0.1.0] - 2026-12-31

Fase 1 - Fondasi: struktur repo, skema MySQL 8, autentikasi, persetujuan privasi,
RBAC dan scoping kelompok, audit log.

### Ditambahkan

- Struktur repo: `backend/`, `frontend/`, `docs/`, `.github/`, `README.md`,
  `.env.example`, `.gitignore`, `CHANGELOG.md`.
- Backend CodeIgniter 4 (`/api/v1`) dengan 4 migrasi MySQL 8 untuk 30 tabel PRD
  Bab 8 (26 MVP + 4 menyusul) dan satu tabel pendukung `login_attempts`.
  Semua InnoDB, `utf8mb4_unicode_ci`, foreign key `RESTRICT`.
- Autentikasi (FR-AUTH-02, 03, 07): login username dan password, token acak yang
  dapat dicabut (hash SHA-256, bukan nilai mentah), cookie `HttpOnly` untuk web
  dan Bearer untuk mobile, idle 14 hari, maksimal 30 hari.
- Pembatasan login: 5 gagal per 15 menit per akun dan 100 per IP (429),
  penghitung di tabel `login_attempts`.
- `must_change_password`: semua endpoint privat selain `/me`,
  `/auth/change-password`, `/auth/logout` dibalas 403 (FR-AUTH-03).
- Ganti password (FR-AUTH-07): minimal 8 karakter, semua token dicabut sesudahnya.
- Reset password oleh pembina (FR-AUTH-04): password sementara acak 12+ karakter,
  berlaku 24 jam, ditampilkan sekali.
- RBAC dan scoping kelompok (SEC-02, FR-AUTH-09): filter `auth`, `role`,
  `mustchangepassword`, `csrfapi`; akses di luar cakupan kelompok dibalas 404.
- Persetujuan privasi (FR-PRV-01, BR-14, BR-20): `privacy`, `halangan`,
  `exact_percentage` (default tidak dicentang). Menyetujui `privacy` membuat
  keanggotaan dengan `joined_date = max(planned_join_date, hari persetujuan)`;
  menarik persetujuan menutup keanggotaan dan menonaktifkan akun.
- Audit log append-only (SEC-11): hanya operasi sisip, tanpa rute ubah atau hapus.
- Pengaturan aplikasi berversi dengan `effective_from` (FR-PRY-05, BR-18).
- Perintah server `ihm:create-superadmin` untuk akun pertama (bukan lewat API publik).
- Pengujian: 104 unit test PHPUnit untuk aturan bisnis dan otorisasi Fase 1.
- Frontend Vue 3, Vite, TypeScript, Vue Router, Pinia, `vite-plugin-pwa`: klien
  REST dengan amplop galat dan penanganan CSRF, store sesi, layar masuk, ganti
  password, pemberitahuan privasi, daftar peserta, serta token desain Apple-style
  (PRD Bab 10). 22 unit test Vitest.
- Dokumentasi: `docs/data-model.md` (skema 30 tabel) dan
  `docs/api-openapi.yaml` (OpenAPI 3.1 untuk endpoint Fase 1).
- CI: PHPUnit dan Vitest, pengecekan tipe, dan pemeriksaan judul PR.

### Catatan lingkungan

- `vite build` gagal dengan kode `0xC0000409` bila path proyek mengandung
  karakter non-ASCII. Di mesin pengembang saat ini path-nya
  `...\OneDrive\ドキュメンチE\Projek Ibadah Mentoring\...`. Sumber dan
  konfigurasi sudah dipastikan benar: proyek yang sama berhasil di-build di
  path ASCII (`built in 751ms`, PWA `precache 21 entries`). Rincian dan cara
  mengatasinya ada di [`frontend/BUILD-NOTE.md`](frontend/BUILD-NOTE.md).
  `vite dev`, `vitest`, dan `vue-tsc` tetap normal di path ini, dan CI GitHub
  Actions berjalan di path ASCII sehingga tidak terpengaruh.

### Keamanan

- SEC-02: otorisasi per objek dari identitas token; akses di luar cakupan 404.
- SEC-03: daftar putih field; `role`, `must_change_password`, `deactivated_at`
  tidak pernah diterima dari klien.
- SEC-04: cookie `Secure`, `HttpOnly`, `SameSite=Lax` dan token anti-CSRF.
- SEC-01: HTTPS dipaksa di produksi (`Config\App` menimpa
  `forceGlobalSecureRequests` saat `ENVIRONMENT === 'production'`), HSTS dikirim
  hanya di atas HTTPS.
- SEC-05: header keamanan global lewat filter `securityheaders`
  (`Content-Security-Policy` dengan `default-src 'none'`, `X-Content-Type-Options`,
  `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy`,
  `Cross-Origin-Opener-Policy`, `Cross-Origin-Resource-Policy`). Dipasang di
  fase `before` karena CI4 melewati filter `after` ketika filter `before`
  mengembalikan respons, sehingga respons 401/403/404 juga mendapat header.
- SEC-07: netralisasi formula Excel dan batas ukuran impor menyusul Fase 2.
- SEC-08: `qr_secret` disimpan `VARBINARY(64)` dan tidak pernah dikirim ke klien.
- SEC-11: audit log append-only, ditegakkan di tingkat basis data dengan trigger
  MySQL `audit_logs_no_update` dan `audit_logs_no_delete` (SQLSTATE 45000),
  bukan hanya konvensi kode.
- FR-AUTH-02: penghitung login menormalkan username ke huruf kecil, sehingga
  mengacak kapitalisasi tidak lagi bisa melewati pembatasan 5 per 15 menit.
  Pencarian `findByUsername` juga tidak lagi peka huruf besar kecil, sehingga
  masuk dengan `ADMIN` tetap menemukan akun `admin`.
