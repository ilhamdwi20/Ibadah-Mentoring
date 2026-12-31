# Ibadah Mentoring

Platform ibadah harian dan monitoring mentoring untuk mahasiswa berumur 18 tahun ke atas.
Website responsif berbasis PWA di atas REST API.

Status: Fase 1 (Fondasi), Fase 2 (Mentoring, API), dan Fase 3 (Yaumiyah, API) selesai (PRD v1.1). Fase 4-5 belum dikerjakan.

## Fitur utama

- Jadwal shalat, countdown, dan adzan saat aplikasi terbuka
- Al-Qur'an, do'a, Al-Ma'tsurat, dan tasbih yang bisa dibaca offline
- Absensi mentoring dengan QR yang berganti tiap 5 detik
- Amalan yaumiyah per siklus mentoring, termasuk mode halangan
- Laporan pembina dalam Excel dan PDF

## Peran

Tamu, peserta, pembina (admin), dan super admin. Tidak ada pendaftaran mandiri: akun dibuat admin.

## Teknologi

| Bagian | Pilihan |
| --- | --- |
| Backend | CodeIgniter 4, REST di `/api/v1` |
| Database | MySQL 8, utf8mb4_unicode_ci (sama di lokal dan server) |
| Frontend | Vue 3, Vite, TypeScript, Vue Router, Pinia |
| PWA | vite-plugin-pwa, Service Worker, IndexedDB, scanner QR |
| Data eksternal | EQuran.id (Al-Qur'an, jadwal shalat), AlQuran.cloud (pembagian juz) |

Data Al-Qur'an diimpor ke server sendiri, tidak dipanggil saat aplikasi berjalan.

## Struktur folder

```
backend/    API CodeIgniter 4
frontend/   website PWA
docs/       PRD dan dokumen teknis
```

## Dokumen

- PRD: [docs/PRD.md](docs/PRD.md) adalah acuan pengembangan.
- Wireframe 29 layar: lihat tautan di bab 10 PRD.

## Tahapan

1. Keputusan awal dan uji coba audio, push, dan kamera
2. Fondasi: akun, privasi, kelompok, audit, backup
3. Mentoring: sesi, QR, kehadiran, laporan
4. Yaumiyah dan laporannya
5. Konten ibadah dan PWA
6. Pengerasan: uji beban, keamanan, aksesibilitas

## Menjalankan proyek

Kebutuhan di komputer lokal: PHP dan Composer, MySQL 8, Node.js, dan Git.

### Backend

```bash
cd backend
composer install

# Siapkan database (utf8mb4_unicode_ci)
mysql -u root -e "CREATE DATABASE ibadah_mentoring CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -e "CREATE DATABASE ibadah_mentoring_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

cp env .env
# Isi database.default.* di .env (lihat .env.example)

php spark migrate

# Akun super admin pertama dibuat lewat perintah server, bukan API publik
php spark ihm:create-superadmin --username admin --name "Admin Utama"

php spark serve --port 8080
```

API berjalan di `http://localhost:8080/api/v1`.

Finalisasi sesi mentoring yang lewat `grace_end_at` dijalankan lewat cron
(Panduan: setiap 5 menit, atau minimal tiap menit di jam mentoring):

```bash
php spark ihm:finalize-sessions
```

Perintah ini idempoten: sesi yang sudah `closed` atau `cancelled` tidak
diproses ulang. Pembina juga dapat memfinalisasi manual lewat
`POST /api/v1/mentoring/sessions/{id}/finalize` sesudah `grace_end_at` lewat.
Ekspor laporan tersedia di
`GET /api/v1/mentoring/reports/attendance/export?format=xlsx|pdf`; daftar
siklus kelompok di `GET /api/v1/cycles`; riwayat kehadiran peserta di
`GET /api/v1/mentoring/attendance/history`. Kontrak rute lengkap ada di
`docs/api-openapi.yaml`.

Catatan Fase 2: lampiran bukti izin/sakit (FR-MNT-13, P2) dan kode input
pendek manual (FR-MNT-09, P2) belum diimplementasikan; skema
`attendance_attachments` sudah tersedia.

Pembekuan snapshot laporan yaumiyah (BR-11, BR-18) dijalankan harian lewat
cron (Panduan: sekali sehari sesudah tengah malam, atau minimal tiap jam):

```bash
php spark ihm:freeze-reports
```

Perintah ini membekukan semua periode yaumiyah yang sudah memenuhi syarat
Final (siklus, bulanan, tahunan) untuk seluruh kelompok. Idempoten: data
sumber yang sama tidak membuat snapshot baru; koreksi data sesudah Final
membuat versi baru berlabel "Final (dikoreksi)". Laporan pembina juga
membekukan snapshot secara malas saat pertama kali dibaca.

Catatan Fase 3: endpoint yaumiyah mencakup `GET/PUT /api/v1/yaumiyah/targets`,
`GET /api/v1/yaumiyah/logs`, `PATCH /api/v1/yaumiyah/logs/{date}`,
`POST /api/v1/yaumiyah/tilawah`, `DELETE /api/v1/yaumiyah/tilawah/{id}`,
`GET/POST /api/v1/yaumiyah/halangan`,
`PATCH/DELETE /api/v1/yaumiyah/halangan/{id}`,
`GET /api/v1/yaumiyah/summary`, `GET /api/v1/yaumiyah/stats`, dan
`GET /api/v1/mentoring/reports/yaumiyah?format=json|xlsx|pdf` (hanya periode
Final). Kontrak rinci ada di `docs/api-openapi.yaml` (`1.4.0-fase3`).

### Frontend

```bash
cd frontend
npm install
npm run dev        # http://localhost:5173, /api diproksi ke :8080
```

### Pengujian

```bash
cd backend && vendor/bin/phpunit --no-coverage
cd frontend && npm run typecheck && npm run test
```

Unit test backend berjalan di SQLite in-memory (tidak perlu database server).
Skema MySQL 8 diverifikasi terpisah dengan `php spark migrate` pada database
sungguhan; perintah itu juga dijalankan di CI.

Catatan: `npm run build` di frontend gagal bila path proyek mengandung karakter
non-ASCII (lihat [frontend/BUILD-NOTE.md](frontend/BUILD-NOTE.md)). Pindahkan
repositori ke path ASCII atau salin `frontend` ke path ASCII untuk membangun.

### Pengaturan produksi untuk keamanan (SEC-01, SEC-05)

- `CI_ENVIRONMENT = production` — `Config\App` lalu otomatis memaksa HTTPS
  (`forceGlobalSecureRequests`) dan mengirim HSTS.
- `app.baseURL = 'https://domain-anda/'` di `.env`.
- `expose_php = Off` di `php.ini`. Tanpa ini PHP mengirim header
  `X-Powered-By: PHP/...` yang membocorkan versi; `removeHeader()` di filter
  tidak cukup karena header itu ditambahkan PHP saat mengirim respons. CI
  memeriksa nilainya.
- Letakkan backend di belakang reverse proxy bersertifikat TLS. Jika proxy
  mengirim `X-Forwarded-Proto`, daftarkan IP-nya di
  `Config\App::$proxyIPs` agar `isSecure()` membacanya.

Status: Fase 1 (Fondasi), Fase 2 (Mentoring, API), dan Fase 3 (Yaumiyah, API) selesai. Fase 4-5 belum dikerjakan.

### Dokumentasi

- PRD: [docs/PRD.md](docs/PRD.md)
- Model data: [docs/data-model.md](docs/data-model.md)
- Kontrak API (OpenAPI): [docs/api-openapi.yaml](docs/api-openapi.yaml)

## Aturan kerja

- Jangan commit password, API key, kunci VAPID, atau file `.env`.
- Jangan commit data peserta asli, backup database, atau file Excel impor.
- Kerjakan perubahan di branch terpisah, lalu gabungkan ke `main` lewat Pull Request.
- Perubahan kebutuhan dicatat di PRD.

## Hak cipta

Proyek privat. Tidak boleh disalin atau disebarkan tanpa izin pemilik.
