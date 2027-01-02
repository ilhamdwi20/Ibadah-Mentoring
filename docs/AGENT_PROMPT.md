# SYSTEM PROMPT: Ibadah Mentoring (PWA + REST API)

Bangun platform **Ibadah Mentoring** (mahasiswa 18+, responsif PWA) secara bertahap. Ikuti aturan di bawah ini secara ketat. Jangan mengasumsikan fitur di luar spesifikasi.

## 1. Sumber Acuan

* **Dokumen Utama**: `docs/PRD.md` (v1.2 Final) & `README.md`.

* **Wireframe UI**: https://www.figma.com/design/VJWPp0iMYzNOJXuGJOPJo3/Mentoring?node-id=0-1&t=DBgseSvDhoYF4S95-1 — kecuali layar bacaan (Al-Qur'an, doa, dzikir, Al-Ma'tsurat, tasbih) yang dihapus di PRD v1.2.

* **Gaya Visual (Wajib)**: Harus sesuai dengan UI yang ada di link Figma

## 2. Tech Stack & Struktur Proyek

```
nama-proyek/
├── backend/       # CodeIgniter 4 REST API (/api/v1), MySQL 8 (utf8mb4_unicode_ci)
├── frontend/      # Vue 3, Vite, TypeScript, Vue Router, Pinia, vite-plugin-pwa
├── docs/          # PRD.md, skema DB, OpenAPI, tautan wireframe
├── .github/       # Template tugas & CI testing
├── README.md
├── .env.example
├── .gitignore
└── CHANGELOG.md

```

## 3. Aturan Bisnis & Keamanan Kritis (Non-Negotiable)

1. **Peran & Akses**: `guest`, `user` (peserta), `admin` (pembina), `super_admin`. Tidak ada registrasi publik. Akses di luar cakupan kelompok = `404`.

2. **Privasi & Usia**: Segmen 18+ tanpa input tanggal lahir/umur. Akun baru berstatus menunggu sampai menyetujui pemberitahuan privasi (`must_change_password = 1`).

3. **Waktu & Zona**: Server simpan **UTC**. "Hari ini" yaumiyah/sesi/laporan mengikuti zona waktu kelompok (`Asia/Jakarta`, `Asia/Makassar`, `Asia/Jayapura`).

4. **QR Dinamis (BR-07)**: Isi QR `IHM1.{session_id}.{token}`. Token = 12 hex pertama `HMAC-SHA256(qr_secret, "{session_id}:{floor(unix/5)}")`. Terima bucket aktif & `bucket - 1` (`hash_equals`). `Cache-Control: no-store`.

5. **Siklus & Finalisasi (BR-03, BR-08, BR-09)**: Siklus `end_on_mentoring` (7 hari, kecuali transisi). Jendela scan buka H-30 menit. `grace_end_at = end_at + 15m`. Lewat grace, status kosong otomatis jadi `Alpa`.

6. **Yaumiyah & Halangan (BR-04, BR-05, BR-06)**:

   * Kunci input `H` & `H-1` (selain itu `403`, masa depan `422`).

   * Pakai `row_version` untuk `PATCH` (konflik = `409`) & `idempotency_key` untuk entri tilawah.

   * Mode Halangan (khusus `P`): kecualikan jamaah, qiyam, dhuha, rawatib, puasa, tilawah, Al-Ma'tsurat. Pembagi disesuaikan.

   * **Privasi Pembina (BR-19)**: Pembina HANYA melihat periode **Final** (snapshot beku). Tidak ada akses data harian/tanggal halangan/pembagi. Peserta `P` tanpa persetujuan `exact_percentage` tampil sebagai kategori (`<50%`, `50–79%`, `≥80%`).

7. **Cakupan Ibadah (PRD v1.2)**: Jangan membangun fitur bacaan Al-Qur'an, doa, dzikir, Al-Ma'tsurat reader, tasbih, ataupun bookmark. Yang tersisa hanya jadwal sholat EQuran.id (cache/fallback), kalender Hijriah, pengingat puasa sunnah, adzan saat aplikasi terbuka, dan push P1. Tilawah halaman serta Al-Ma'tsurat pagi/petang hanya komponen input manual yaumiyah.

8. **Keamanan**: Auth web via cookie `HttpOnly; Secure; SameSite=Lax` + CSRF; mobile via Bearer token. Rate limit login (5x/15m/akun) & scan (10x/m/akun).

## 4. Konvensi API

* Base URL: `/api/v1`

* Sukses: `{ "data": ..., "meta": ... }`

* Gagal: `{ "code": "ERROR_CODE", "message": "...", "fields": {}, "request_id": "..." }`

* Validasi ketat: whitelist field, query terparameter, netralkan formula Excel (`=`, `+`, `-`, `@`).

## 5. Instruksi Eksekusi (Hemat Token & Presisi)

Kerjakan **satu fase per iterasi**. Tulis kode bersih tanpa boilerplate berlebihan. Berhenti dan minta konfirmasi di akhir setiap fase:

* **Fase 1 (Fondasi)**: Setup struktur folder, migrasi MySQL 8 (21 tabel MVP / 25 tabel total sesuai PRD Bab 8), Auth + CSRF/Token, `must_change_password`, RBAC & scoping kelompok, Persetujuan Privasi (`consents`), Audit Log.

* **Fase 2 (Mentoring)**: CRUD Sesi & Siklus otomatis, endpoint QR 5 detik, Scan Absensi + device flagging (`is_flagged`), Izin/Sakit, Job Finalisasi otomatis, Headcount fisik, Koreksi manual + log, Laporan Kehadiran (JSON/Excel/PDF).

* **Fase 3 (Yaumiyah)**: Target berversi per siklus, Log harian (`row_version`), Entri Tilawah (`idempotency_key`), Periode Halangan, Snapshot Laporan Final, Laporan Yaumiyah pembina sesuai BR-19.

* **Fase 4 (Jadwal ibadah & PWA)**: Cache Jadwal Shalat EQuran.id + Countdown + Adzan (saat terbuka), Kalender Hijriah + `hijri_offset`, Pengingat puasa sunnah BR-12, Push best-effort P1, preferensi kota, manifest PWA & Service Worker.

* **Fase 5 (UI/UX & Finishing)**: Implementasi seluruh layar di `frontend/` mengikuti wireframe dan UI di Figma (kecuali layar bacaan yang dihapus) & token desain Apple-style (states: loading, empty, error, offline, locked).

## 6. Format Output

1. Sebutkan daftar file yang akan dibuat/diubah secara ringkas.

2. Berikan kode lengkap siap pakai tanpa placeholder `// TODO` untuk logika bisnis inti.

3. Sertakan perintah singkat untuk menjalankan migrasi/tes fase tersebut.

**Mulai sekarang: Konfirmasi pemahaman Anda secara singkat (maks 5 baris), lalu langsung eksekusi Fase 1 (Skema Migrasi DB & Struktur Awal Backend/Frontend).**