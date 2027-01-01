# Ibadah Mentoring

Platform ibadah harian dan monitoring mentoring untuk mahasiswa berumur 18 tahun ke atas.
Website responsif berbasis PWA di atas REST API.

Status: Fase 1 (Fondasi), Fase 2 (Mentoring), Fase 3 (Yaumiyah), Fase 4 (Ibadah & PWA), dan Fase 5 (UI/UX dan penyelesaian) selesai (PRD v1.1).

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
7. Ekspansi: P2, UI multi-kelompok, aplikasi mobile

Status per fase (Fase 1-5 selesai dikerjakan; lihat [CHANGELOG.md](CHANGELOG.md)
dan PRD bab 13 untuk exit criteria):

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

Perintah ini membekukan semua periode yaumiyah dan kehadiran yang sudah
memenuhi syarat Final (siklus, bulanan, tahunan) untuk seluruh kelompok.
Idempoten: data sumber yang sama tidak membuat snapshot baru; koreksi data
sesudah Final membuat versi baru berlabel "Final (dikoreksi)". Laporan pembina
juga membekukan snapshot secara malas saat pertama kali dibaca.

Catatan Fase 3: endpoint yaumiyah mencakup `GET/PUT /api/v1/yaumiyah/targets`,
`GET /api/v1/yaumiyah/logs`, `PATCH /api/v1/yaumiyah/logs/{date}`,
`POST /api/v1/yaumiyah/tilawah`, `DELETE /api/v1/yaumiyah/tilawah/{id}`,
`GET/POST /api/v1/yaumiyah/halangan`,
`PATCH/DELETE /api/v1/yaumiyah/halangan/{id}`,
`GET /api/v1/yaumiyah/summary`, `GET /api/v1/yaumiyah/stats`, dan
`GET /api/v1/mentoring/reports/yaumiyah?format=json|xlsx|pdf` (hanya periode
Final). Kontrak rinci ada di `docs/api-openapi.yaml` (`1.4.0-fase3`).

#### Konten ibadah dan PWA (Fase 4)

Jadwal sholat, kalender Hijriah, Al-Qur'an, dan dzikir disajikan dari database
server sendiri. EQuran.id dipakai saat impor (teks Al-Qur'an, terjemah Kemenag
RI, jadwal sholat) dan AlQuran.cloud untuk pemetaan juz; aplikasi yang berjalan
tidak memanggil penyedia tersebut untuk konten. Setiap dataset dicatat di
`content_versions` beserta checksum SHA-256 dan referensi sumber, lisensi,
tashih, serta verifikator (FR-CNT-01).

Siapkan data awal setelah `php spark migrate`:

```bash
# Impor kota, Al-Qur'an, doa, Al-Ma'tsurat, dan tasbih.
# --verified-by, --tashih-ref, dan --license-ref wajib (gerbang rilis konten).
php spark ihm:import-content --dataset all \
  --verified-by "Nama Verifikator" \
  --tashih-ref "Nomor tashih/konfirmasi" \
  --license-ref "Dasar izin penggunaan data" \
  --version 2026.12.1

# Opsional: isi cache jadwal sholat bulan ini dan bulan depan untuk semua kota.
php spark ihm:sync-prayer-schedules

# Atau satu bulan/kota tertentu (kode kota diambil dari GET /api/v1/cities):
php spark ihm:sync-prayer-schedules --month 2026-12 --city c950c3611e470
```

`quran` harus diimpor sebelum `dhikr` karena sebagian butir Al-Ma'tsurat merujuk
ayat. `--dataset cities|quran|dhikr` dapat dijalankan terpisah;
`--without-tafsir` dan `--without-doa` melewati data opsional dari EQuran.id.

Endpoint publik Fase 4: `GET /api/v1/cities`,
`GET /api/v1/prayer-schedules?city=kode&month=YYYY-MM`,
`GET /api/v1/calendar/hijri`, `GET /api/v1/calendar/fasting`,
`GET /api/v1/quran/surahs`, `GET /api/v1/quran/surahs/{id}`,
`GET /api/v1/quran/juz/{n}`, `GET /api/v1/content/dhikr?type=`,
dan `GET /api/v1/meta/version`. Endpoint login:
`PUT /api/v1/me/prayer-preference`, `GET/POST /api/v1/bookmarks`,
`PUT /api/v1/bookmarks/last-read`, dan `DELETE /api/v1/bookmarks/{id}`.
Kontrak rinci ada di `docs/api-openapi.yaml` (`1.6.0-fase4-fixes`).

Perbaikan audit Fase 1-4 (`1.6.0-fase4-fixes`): endpoint pengelolaan akun
lengkap `PATCH /api/v1/admin/users/{id}`, `POST /api/v1/admin/users/import`,
`POST /api/v1/admin/users/{id}/reactivate`,
`POST /api/v1/admin/users/{id}/memberships`,
`POST /api/v1/admin/users/{id}/memberships/close`, dan
`POST /api/v1/admin/privacy-notices` (super admin). Penulisan data peserta
dengan persetujuan privasi basi ditolak 403 `PRIVACY_CONSENT_REQUIRED` sampai
persetujuan ulang diberikan. Menarik persetujuan privasi menutup keanggotaan,
menonaktifkan akun, dan mencabut token; pembina harus mengaktifkan kembali
akun sebelum peserta dapat menyetujui ulang. Laporan Final dibekukan sebagai
snapshot dan koreksi diberi label "Final (dikoreksi)".

Frontend menyediakan layar `/ibadah` (jadwal sholat, countdown, adzan saat
aplikasi terbuka, Hijriah, pengingat puasa), `/ibadah/quran` (per surah dan per
juz, bookmark privat), dan `/ibadah/dzikir` (doa, Al-Ma'tsurat Sughro/Kubro
pagi/petang, tasbih, pintasan "Catat ke Yaumiyah"). Salinan offline disimpan di
IndexedDB atas nama `ihm_offline` dan diganti utuh bila `content_version` naik;
cache offline dapat dihapus dari layar Ibadah tanpa menghapus data server.

Catatan Fase 4: langganan push dan pengingat puasa berbasis push
(FR-PRY-06/08) belum diimplementasikan karena memerlukan spike/VAPID sesuai
PRD Bab 7; pengingat puasa saat ini berupa banner H-1 di aplikasi setelah
Maghrib. Tajwid hanya ditampilkan bila datanya tersedia di server; impor
tajwid menunggu konfirmasi lisensi dan verifikasi 100 ayat contoh. Berkas
`frontend/public/audio/adzan.wav` masih placeholder untuk diganti rekaman
berlisensi (PO-03). Catatan atribusi "EQuran.id (teks Kemenag RI) · AlQuran.cloud
(peta juz)" tampil di layar Al-Qur'an.

#### Fase 5 - UI/UX dan penyelesaian

Frontend mengikuti wireframe/UI/prototype Figma (29 frame) dengan palet hijau:
latar `#f4f6f3`, kartu `#ffffff` bersendikan `#e3e9e4`, aksen `#1b5741`,
aksen lembut `#e7f3ed`, teks `#13251e`/`#33463e`/`#6c7b74`. Token ada di
`frontend/src/styles/tokens.css` (termasuk mode gelap) dan komponen dasar di
`frontend/src/styles/base.css`.

- Kerangka mobile-first dengan navigasi bawah 5 butir dan tombol Dzikir di
  tengah (`components/BottomNav.vue`); layar penuh untuk masuk, pemindai QR,
  dan dzikir.
- Enam kondisi tampilan yang seragam lewat `components/StateBlock.vue`:
  memuat, kosong, gagal, offline, berhasil, dan terkunci.
- Rute baru: `/ibadah/yaumiyah`, `/ibadah/rekap`, `/ibadah/target`,
  `/ibadah/izin`, `/izinkan-scan`, `/ibadah/kota`, `/ibadah/dzikir/doa`,
  `/ibadah/dzikir/matsurat`, `/akun`, `/akun/pengaturan`, serta rute admin
  `/admin/sesi`, `/admin/sesi/:id/kehadiran`, `/admin/laporan`,
  `/admin/peserta`, `/admin/kelompok`, `/admin/pengaturan`. Rute admin
  memerlukan `requiresSuperAdmin` untuk aksi khusus super admin.
- Layar Fase 5: Yaumiyah harian dengan stepper per komponen dan kunci
  `row_version` (konflik 409 memuat ulang), Rekap, Target, Izin/halangan,
  pemindai QR kehadiran, jadwal kota, Doa, Al-Ma'tsurat, Akun, Pengaturan
  akun, serta layar admin untuk sesi, kehadiran, laporan, peserta, kelompok,
  dan pengaturan.
- Tampilan ulang: Beranda, Masuk (dengan "Lanjut tanpa login"), Aktivasi akun
  (password sementara + pemberitahuan privasi + checkbox persetujuan),
  Jadwal Sholat, Al-Qur'an (tab Surat/Juz/Bookmark dan kartu "Terakhir
  dibaca"), Pembaca (kartu "Catat tilawah"), Dzikir dan tasbih (kartu tasbih
  hijau gelap), Privasi, dan Halaman tidak ditemukan.
- Fitur backend yang belum ada (data-requests, pengumuman) menampilkan
  penjelasan "segera hadir" tanpa memanggil API palsu.
- Test frontend Fase 5: `lib/yaumiyahScreen.spec.ts`, `lib/dayLabel.spec.ts`,
  `lib/weekday.spec.ts`, dan `stores/yaumiyahScreen.spec.ts`.
- Test komponen dan layar Fase 5: `components/StateBlock.spec.ts`,
  `components/BottomNav.spec.ts`, `views/LoginView.spec.ts`,
  `views/ChangePasswordView.spec.ts`, `views/YaumiyahView.spec.ts`, dan
  `views/ScanView.spec.ts`. Total 22 berkas / 188 test.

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

Status: Fase 1 (Fondasi), Fase 2 (Mentoring), Fase 3 (Yaumiyah), Fase 4 (Ibadah & PWA), dan Fase 5 (UI/UX dan penyelesaian) selesai.

### Dokumentasi

- PRD: [docs/PRD.md](docs/PRD.md)
- Model data: [docs/data-model.md](docs/data-model.md)
- Kontrak API (OpenAPI): [docs/api-openapi.yaml](docs/api-openapi.yaml)
- Catatan pengerasan (NFR-01/02/08): [docs/pengerasan.md](docs/pengerasan.md)

## Aturan kerja

- Jangan commit password, API key, kunci VAPID, atau file `.env`.
- Jangan commit data peserta asli, backup database, atau file Excel impor.
- Kerjakan perubahan di branch terpisah, lalu gabungkan ke `main` lewat Pull Request.
- Perubahan kebutuhan dicatat di PRD.

## Hak cipta

Proyek privat. Tidak boleh disalin atau disebarkan tanpa izin pemilik.
