# Riwayat perubahan

Format mengikuti [Keep a Changelog](https://keepachangelog.com/id/1.1.0/),
penomoran versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [Belum dirilis]

### Revisi dokumen PRD v1.2 - penghapusan konten bacaan (2 Jan 2027)

Hanya dokumen rancangan yang diubah; kode backend dan frontend belum diubah.

#### Diubah

- `docs/PRD.md` naik ke v1.2: menghapus FR-QRN-01..09, FR-AUTH-06, FR-CNT-01,
  PO-17, PO-18, UAT-02, dan UAT-08; total menjadi 49 requirement dan 25 tabel
  (21 MVP + 4 menyusul). BR-01..BR-21 tidak berubah.
- `docs/data-model.md`: tabel `quran_surahs`, `quran_ayahs`, `dhikr_items`,
  `content_versions`, dan `user_bookmarks` dihapus dari model data.
  `tilawah_entries`, `matsurat_am`, dan `matsurat_pm` tetap sebagai input manual
  yaumiyah.
- `docs/api-openapi.yaml` (`1.7.0-prd-v1.2`): endpoint `/quran/*`,
  `/content/dhikr`, `/bookmarks*`, dan `/meta/version` beserta skemanya
  dihapus.
- `README.md`: cakupan fitur, teknologi, dan layar Fase 4-5 mengikuti PRD
  v1.2; warna teks sekunder diperbarui ke `#5a6b63` dan jumlah test frontend
  menjadi 189. Catatan kode lama yang masih memuat fitur bacaan ditambahkan.
- `docs/AGENT_PROMPT.md`: acuan PRD v1.2 dan larangan membangun fitur bacaan.
- `docs/pengerasan.md`: catatan bahwa hasil audit yang menyebut rute bacaan
  adalah catatan implementasi sebelum revisi v1.2.
- UI/PWA: navigasi peserta menjadi Beranda, Jadwal, Amalan, Rekap, Akun;
  offline hanya untuk jadwal sholat.

#### Dihapus dari rancangan

- Fitur Al-Qur'an (surat, juz, ayat, tajwid, bookmark, terakhir dibaca), doa,
  dzikir, layar baca Al-Ma'tsurat, dan tasbih digital.
- Dataset offline bacaan (`quran`, `quran_juz`, `dhikr`) dan gerbang rilis
  konten bacaan.

### Fase 5 - UI/UX dan penyelesaian (Figma)

Mengikuti wireframe, UI, dan prototipe Figma (frame P0-P16, M1-M7, A1-A4,
S1) dengan palet hijau (`#1b5741` aksen, latar `#f4f6f3`, kartu `#e3e9e4`).
Tidak mengubah aturan bisnis BR-01..BR-21 dan tidak menambah endpoint backend.

#### Ditambahkan

- Token desain dan komponen dasar: `frontend/src/styles/tokens.css`
  (termasuk mode gelap), `frontend/src/styles/base.css` (tombol, kartu,
  field, segmented, chip, list-row, progress, avatar, notice, arabic),
  `components/StateBlock.vue` (enam kondisi S1: memuat, kosong, gagal,
  offline, berhasil, terkunci), `components/BottomNav.vue` (navigasi bawah
  5 butir dengan tombol Dzikir di tengah).
- Kerangka aplikasi mobile-first `App.vue` (layar penuh untuk `login`,
  `scan`, `dzikir`), router Fase 5 lengkap dengan penjaga `requiresSuperAdmin`.
- Tipe dan klien Yaumiyah Fase 5: `types/fase5.ts`, `api/yaumiyah.ts`,
  `lib/yaumiyahScreen.ts`, `lib/dayLabel.ts`, `lib/weekday.ts`,
  `stores/yaumiyahScreen.ts`.
- Layar baru: Yaumiyah (P3/P4), Rekap (P9), Target (P11), Izin (P10),
  Pemindai QR (P8), Kota (P7), Doa (P13), Al-Ma'tsurat (P12), Akun (P16),
  Pengaturan akun, serta layar admin Sesi (M1/M2), Kehadiran (M3),
  Laporan (M4), Peserta (M5), Kelompok (M6), Pengaturan (A3).
- Tampilan ulang sesuai Figma: Beranda (P2), Masuk (P0), Aktivasi akun /
  ganti password (P1, memuat kartu pemberitahuan privasi + checkbox
  persetujuan), Jadwal Sholat, Al-Qur'an (P5, tab Surat/Juz/Bookmark dan
  kartu "Terakhir dibaca"), Pembaca + kartu "Catat tilawah" (P14),
  Dzikir dan tasbih (P6), Privasi, Peserta admin, dan Halaman tidak ditemukan.
- Test frontend Fase 5: `lib/yaumiyahScreen.spec.ts` (17),
  `lib/dayLabel.spec.ts` (11), `lib/weekday.spec.ts` (4),
  `stores/yaumiyahScreen.spec.ts` (7).
- Test komponen dan layar Fase 5 (fase berikutnya): `components/StateBlock.spec.ts` (7),
  `components/BottomNav.spec.ts` (7), `views/LoginView.spec.ts` (6),
  `views/ChangePasswordView.spec.ts` (5), `views/YaumiyahView.spec.ts` (6),
  `views/ScanView.spec.ts` (6). Total frontend 22 berkas / 189 test.
  `frontend/vitest.config.ts` kini memuat plugin `@vitejs/plugin-vue` agar
  berkas `.vue` ditransformasi dalam test.
- Layar untuk fitur backend yang belum ada (data-requests P15/A4, pengumuman
  M7) menampilkan penjelasan "segera hadir" tanpa memanggil API palsu.

#### Diperbaiki (audit browser Fase 5)

- Sesi hilang setelah memuat ulang halaman: `auth.restore()` kini
  single-flight (`return restorePromise`), sehingga penjaga router menunggu
  `GET /me` selesai sebelum menilai `isAuthenticated`. Sebelumnya panggilan
  kedua langsung kembali `undefined` selama restore berjalan dan pengguna
  dilempar ke `/masuk` walau sesi masih sah. Test regresi di
  `stores/auth.spec.ts`.
- `StateBlock`: `data-state` kini ada pada elemen `[data-testid="state"]`
  (sebelumnya hanya kelas `state--*`), dan `hint` dapat disembunyikan dengan
  string kosong; sebelumnya `withDefaults` mengubah `hint: null` menjadi
  `undefined` sehingga chip bawaan tetap muncul.

#### Pengerasan (NFR)

- `docs/pengerasan.md`: hasil uji NFR-01, NFR-02, NFR-08 di lingkungan lokal
  beserta cara mengulang dan yang masih terbuka.
- NFR-01: 60 scan berurutan, p95 173 ms loopback (373 ms dengan RTT simulasi
  100 ms) - lulus.
- NFR-02: 100 scan (100 akun, 5 gelombang x 20) selesai 23,7 detik tanpa
  gagal pada `php spark serve` single worker - lulus. SEC-09 tetap membatasi
  10 scan/menit per akun, jadi uji memakai 100 akun berbeda.
- NFR-08: audit otomatis Playwright 26 rute - target sentuh >= 24 px, nama
  aksesibel lengkap, 0 `img` tanpa `alt`, satu `h1` per layar.
- NFR-08 kontras terukur (`a11y-contrast.mjs`, 24 rute x 2 tema): 0 temuan
  WCAG 1.4.3 setelah perbaikan token dan komponen (sebelumnya 13 tamu, 150
  peserta, 47 admin). Token `--text-secondary`/`--text-tertiary` mode terang
  menjadi `#5a6b63`; token baru `--text-on-accent`, `--surface-accent`,
  `--text-on-accent-surface`, `--text-on-accent-muted`, dan
  `--accent-on-dark` untuk teks di atas aksen solid atau permukaan lembut.
- NFR-08 reflow/zoom emulasi (`a11y-zoom.mjs`, 24 rute): reflow 320 px 0
  masalah, zoom 200% (viewport 640x400) 0 masalah; `.doa__translation`
  `overflow-wrap: anywhere` dan `.page-head` `flex-wrap: wrap`.
- Pembaca layar nyata, urutan fokus papan ketik penuh, dan zoom menu peramban
  sungguhan masih perlu uji manual.

#### Audit browser (Chromium 390x844, backend + MySQL 8.4 lokal)

- 26 rute publik dan privat ter-render tanpa `pageerror`; login, aktivasi
  akun (P1), persetujuan privasi, ganti password, Yaumiyah (stepper PATCH
  `row_version` 0 -> 1), Rekap, Target, Izin, Al-Qur'an, Dzikir, layar admin,
  mode gelap, dan pembacaan offline dari IndexedDB berfungsi.
- `403` pada `GET /yaumiyah/halangan` untuk peserta laki-laki adalah aturan
  bisnis yang benar (BR) dan tidak ditampilkan sebagai galat oleh UI.

### Audit Fase 1-4

Audit dan perbaikan Fase 1-4 agar backend dan frontend sinkron dengan PRD v1.1
tanpa mengubah aturan bisnis BR-01..BR-21.

### Ditambahkan

- Endpoint P0 yang belum ada: `PATCH /admin/users/{id}` (ubah nama/gender/
  kelompok/rencana bergabung dengan whitelist field), `POST /admin/users/import`
  (impor peserta `.xlsx` multipart atau `file_base64`, atomik, maksimal 500
  baris, password sementara sekali tampil, formula dinetralkan SEC-07),
  `POST /admin/users/{id}/reactivate`, `POST /admin/users/{id}/memberships`
  (buka/pindah kelompok dengan penjagaan BR-15, hanya super admin untuk
  pindah), `POST /admin/users/{id}/memberships/close`, dan
  `POST /admin/privacy-notices` (super admin, 201, versi unik, audit).
- `App\Libraries\XlsxReader` (pembaca XLSX tanpa ekstensi zip) dan
  `App\Libraries\MembershipRules` (aturan tanggal buka/tutup/transfer
  keanggotaan).
- Gerbang persetujuan privasi basi (`PrivacyConsentFilter`): penulisan data
  peserta ditolak 403 `PRIVACY_CONSENT_REQUIRED` setelah pemberitahuan material
  baru terbit sampai peserta menyetujui ulang; pembacaan dan endpoint auth
  tetap boleh.
- Snapshot laporan kehadiran dan yaumiyah periode Final beserta versi
  `snapshot_version` dan label "Final (dikoreksi)" saat ada koreksi;
  `ihm:freeze-reports` kini membekukan laporan kehadiran juga.
- `FaseAuditFixTest` (39 test) dan perluasan test frontend; total backend
  232 test / 1622 assertion, frontend 12 berkas / 111 test.

### Diperbaiki

- BR-20 privasi: menarik persetujuan menutup keanggotaan, mengembalikan
  `pending_group_id`, menonaktifkan akun, dan mencabut semua token aktif;
  aktivasi kembali oleh pembina mencabut persetujuan lama sehingga pengguna
  harus menyetujui ulang. Persetujuan ulang memberlakukan ulang keanggotaan;
  baris persetujuan lama ditandai dicabut. Frontend mengakhiri sesi lokal
  setelah penarikan persetujuan privasi dan menyegarkan status saat menerima
  `PRIVACY_CONSENT_REQUIRED`.
- Keamanan akun: melarang nonaktifkan/ubah peran diri sendiri (403); penjaga
  super admin aktif terakhir (`409 LAST_SUPER_ADMIN`) menghitung dengan benar
  dengan mengecualikan target; admin biasa tidak dapat menonaktifkan akun
  pengelola lain; perubahan peran mencabut token akun target; aktivasi kembali
  akun aktif ditolak `409 NOT_DEACTIVATED`.
- Laporan historis: peserta nonaktif tetap dihitung/ditampilkan pada laporan
  kehadiran dan yaumiyah periode saat ia masih anggota; tanggal tutup
  keanggotaan mengikuti `MembershipRules::closingLeftDate()`; peserta
  perempuan yang menarik persetujuan halangan dikeluarkan dari snapshot yang
  belum Final, snapshot Final tetap (BR-20).
- Hitungan percobaan login dibersihkan hanya untuk nama pengguna kanonik.
- Perbaikan validasi dan integritas: `device` memakai `effective_from` yang
  benar, batas harian tilawah dikunci dalam transaksi (0 halaman bukan hari
  terisi), konflik unik log harian dibalas 409 `VERSION_CONFLICT`, kunci
  idempotensi tilawah yang sudah dihapus lunak dibalas 409
  `IDEMPOTENCY_CONFLICT`, validasi pengaturan `effective_from` dan
  `mushaf_total_pages` 1-2000, tanggal lokal sesi laporan kehadiran,
  persetujuan `halangan`/`exact_percentage` untuk akun laki-laki ditolak
  422 `NOT_APPLICABLE`, `GET /admin/users?group_id=` tidak valid dibalas 422.
- Frontend: perbaikan dari audit Fase 1-4 (sinkronisasi sesi/CSRF, penanganan
  galat jaringan/offline, pembersihan data perangkat saat logout, aksesibilitas
  dan konsistensi tipe API, serta pembaruan tampilan laporan
  "Final (dikoreksi)").
- `docs/api-openapi.yaml` `1.6.0-fase4-fixes`.

### Catatan

- Tetap ditunda: langganan push (FR-PRY-06/08), data-requests dan pengumuman
  (P1/P2), lampiran/kode manual mentoring (P2), impor tajwid (menunggu lisensi
  dan verifikasi 100 ayat), dan `adzan.wav` placeholder (PO-03). Fase 5
  (UI/UX) diimplementasikan pada bagian di atas.

## [0.4.0] - 2026-12-31

Fase 4 (Ibadah & PWA): jadwal sholat, kalender Hijriah/puasa, reader
Al-Qur'an dan dzikir offline, bookmark privat, serta PWA yang dapat dipakai
tanpa jaringan sesuai PRD v1.1 (FR-PRY-01..07, FR-QRN-01..09, FR-CNT-01,
SEC-10, UAT-01/02/08).

### Ditambahkan

- Jadwal sholat publik (`GET /cities`, `GET /prayer-schedules`,
  FR-PRY-01..04): daftar kota per provinsi dengan zona WIB/WITA/WIT; jadwal
  bulanan dari EQuran.id (metode Kemenag RI) disimpan di
  `prayer_schedules_cache`. Cache lengkap dan segar (<24 jam) dipakai ulang
  tanpa memanggil penyedia; bila penyedia gagal dan cache tersedia, respons
  200 dengan `meta.source = "cache"`, `meta.stale = true`, dan
  `meta.notice = "Menampilkan jadwal tersimpan."`; tanpa cache dibalas 502
  `PRAYER_PROVIDER_UNAVAILABLE`. Perintah
  `php spark ihm:sync-prayer-schedules [--month YYYY-MM] [--city kode]`
  menyegarkan bulan berjalan dan bulan depan.
- Kalender Hijriah dan pengingat puasa (`GET /calendar/hijri`,
  `GET /calendar/fasting`, FR-PRY-05..07): konversi tabular Kuwaiti dengan
  `hijri_offset` (-1/0/+1) dari `app_settings` berversi (BR-18), nama bulan
  dan hari Indonesia. Aturan puasa sunnah BR-12: Senin/Kamis, Ayyamul Bidh
  13-15 (Dzulhijjah hanya 14-15), tanpa pernah mengingatkan Ramadhan,
  1 Syawal, dan 10-13 Dzulhijjah.
- Reader Al-Qur'an publik (`GET /quran/surahs`, `/quran/surahs/{id}`,
  `/quran/juz/{n}`, FR-QRN-01/02/09): 114 surah dan 6236 ayat dengan teks Arab,
  terjemah Kemenag, latin, tafsir, dan URL audio CDN; navigasi surah dan
  30 juz memakai pemetaan AlQuran.cloud. `GET /meta/version` menerbitkan
  `content_version` dan checksum SHA-256 dataset `quran`, `quran_juz`, dan
  `dhikr` yang dipublikasikan lewat `content_versions` (FR-CNT-01: sumber,
  lisensi, tashih, verifikator, dan checksum wajib lengkap).
- Konten dzikir publik (`GET /content/dhikr?type=&variant=&session=`,
  FR-QRN-03/04): doa, Al-Ma'tsurat Sughro/Kubro pagi/petang, dan tasbih;
  setiap butir mencantumkan sumber hadis/kitab dan verifikator. Seed
  `backend/resources/content/dhikr_seed.json` berisi 28 butir Al-Ma'tsurat
  dan 5 butir tasbih.
- Impor konten server (`php spark ihm:import-content --dataset all`,
  FR-CNT-01): mengimpor kota, Al-Qur'an (EQuran.id + peta juz AlQuran.cloud),
  dan dzikir dalam satu kali jalan; urutan `quran` sebelum `dhikr`; penggantian
  utuh dalam transaksi. Mencatat checksum dan referensi tashih/lisensi di
  `content_versions`. Tidak ada panggilan EQuran.id saat aplikasi berjalan.
- Preferensi kota pengguna login (`PUT /me/prayer-preference`, FR-PRY-02) dan
  `prayer_preference` pada `GET /me`; pilihan tamu tersimpan di perangkat.
- Bookmark dan terakhir dibaca privat (`GET/POST /bookmarks`,
  `DELETE /bookmarks/{id}`, `PUT /bookmarks/last-read`, FR-QRN-06): hanya
  milik pengguna sendiri; bookmark pengguna lain dibalas 404; menekan ulang
  ayat yang sama memperbarui catatan (200, `meta.replayed = true`); satu baris
  `last_read` per pengguna tersinkron di semua perangkat.
- Frontend PWA Fase 4:
  - Sinkronisasi konten ke IndexedDB (`ihm_offline`) berdasarkan
    `content_version` dan checksum; bila versi naik seluruh dataset diganti
    utuh dalam satu transaksi. Offline memakai salinan perangkat dengan pesan
    galat berbahasa Indonesia dan tombol coba lagi.
  - Jadwal sholat dengan pemilih provinsi/kota, countdown ke waktu sholat
    berikutnya yang tidak bergantung zona waktu perangkat, cache bulan berjalan
    dan bulan depan (31 Desember setelah Isya tetap menuju Subuh 1 Januari),
    pengingat puasa H-1 setelah Maghrib, badge Hijriah di semua layar.
  - Suara adzan saat aplikasi terbuka setelah "Aktifkan Suara Adzan", sekali
    per waktu sholat dalam jendela satu menit, tombol uji suara, dan
    keterangan bahwa adzan tidak bersuara saat aplikasi ditutup. Berkas
    `frontend/public/audio/adzan.wav` masih placeholder untuk diganti rekaman
    berlisensi (PO-03).
  - Reader Al-Qur'an per surah dan juz, pencarian ke ayat lewat hash, toggle
    terjemah/latin/tafsir/tajwid, ukuran huruf Arab, mode gelap, audio CDN
    dengan pesan galat dan coba lagi.
  - Dzikir doa/Al-Ma'tsurat/tasbih, tasbih digital yang hitungannya bertahan
    saat pindah layar dan dapat direset.
  - Pintasan "Catat ke Yaumiyah" (FR-QRN-07, BR-04): hanya untuk peserta;
    tombol dan tawaran tilawah disembunyikan pada tanggal halangan; ketuk dua
    kali tidak menggandakan permintaan; halaman tilawah tidak pernah negatif;
    kunci idempotensi dipakai ulang saat coba lagi; konflik versi memuat ulang
    data terbaru.
  - Preferensi perangkat (mode gelap, ukuran huruf, suara adzan, kota tamu)
    dan hapus cache offline tanpa menghapus data server (FR-QRN-08).
  - Service Worker tidak pernah menyimpan respons `/api/` (NetworkOnly,
    SEC-10); audio adzan ikut precache. Logout menghapus IndexedDB, Cache
    Storage, dan seluruh kunci `localStorage` berawalan `ihm.`.
- `docs/api-openapi.yaml` `1.5.0-fase4`: seluruh path, parameter, skema, dan
  respons Fase 4.
- Pengujian: `Fase4ContentTest` (15 test, 320 assertion) untuk gerbang rilis
  konten, kota/jadwal sholat dan fallback cache, validasi, kalender Hijriah,
  BR-12, Al-Qur'an, dzikir, bookmark privat, dan preferensi kota; total suite
  backend 193 test. Frontend 12 berkas / 97 test Vitest untuk logika zona
  waktu dan adzan, Hijriah/BR-12, IndexedDB, pembersihan logout, preferensi,
  sinkronisasi berversi, jadwal sholat, bookmark privat, dan pintasan
  Yaumiyah.

### Diketahui belum dikerjakan

- Langganan push dan pengingat puasa berbasis push (FR-PRY-06/08, PRY-06/08)
  belum diimplementasikan; PRD Bab 7 mensyaratkan spike/VAPID lebih dulu.
  Pengingat puasa saat ini berupa banner H-1 di aplikasi setelah Maghrib.
- Data tajwid hanya ditampilkan bila tersedia di database; impor tajwid dari
  sumber berlisensi menunggu konfirmasi lisensi dan verifikasi 100 ayat contoh
  (FR-QRN-09).
- UI/UX lengkap Fase 5, pengumuman, dan permintaan data belum dikerjakan.
- `frontend/public/audio/adzan.wav` adalah placeholder yang dihasilkan skrip
  proyek (`frontend/scripts/make-adzan-placeholder.mjs`); ganti dengan rekaman
  berlisensi sebelum rilis (PO-03).

## [0.3.0] - 2026-12-31

Fase 3 (Yaumiyah): amalan harian peserta, target berversi, halangan, dan
laporan yaumiyah pembina sesuai PRD v1.1 (FR-YMY-01..09, FR-RPT-01/02/03/06,
BR-04/05/06/11/16/18/19/20/21, UAT-06/07/10/12/13/16/22).

### Ditambahkan

- Target yaumiyah per siklus (`GET/PUT /yaumiyah/targets`, FR-YMY-04/08):
  target pertama berlaku pada siklus berjalan; perubahan berikutnya disimpan
  dengan `effective_cycle_start` siklus berikutnya sehingga laporan siklus
  lama tidak berubah. `jamaah` selalu 5 x hari; komponen hitungan 0-7 per
  minggu; tilawah dibatasi `mushaf_total_pages` x 7 dan dibulatkan sekali
  sesuai BR-05.
- Log harian (`GET /yaumiyah/logs`, `PATCH /yaumiyah/logs/{date}`,
  FR-YMY-01..03/09): satu baris per `log_date` dengan `row_version` per baris;
  versi basi ditolak 409 `VERSION_CONFLICT` dengan baris terbaru. Tanggal H
  dan H-1 diterima, H-2 ditolak 403 `LOG_LOCKED`, tanggal depan 422
  `FUTURE_DATE`; `group_id_snapshot` mengikuti keanggotaan pada tanggal log
  (BR-16). Hari kosong tetap ditampilkan dengan `row_version` 0.
- Entri tilawah (`POST /yaumiyah/tilawah`, `DELETE /yaumiyah/tilawah/{id}`,
  FR-YMY-09): `idempotency_key` unik per peserta; kiriman ulang isi sama
  dijawab 200 `meta.replay = true`, isi berbeda 409 `IDEMPOTENCY_CONFLICT`.
  Total halaman harian tidak melebihi `mushaf_total_pages`; hapus berupa soft
  delete dengan kunci H/H-1 yang sama.
- Periode halangan (`GET/POST /yaumiyah/halangan`,
  `PATCH/DELETE /yaumiyah/halangan/{id}`, FR-YMY-05/07): hanya peserta
  perempuan dengan persetujuan `halangan` aktif. Tanggal tambah/hapus harus
  dalam batas koreksi BR-06; tanggal depan 422 `FUTURE_DATE`, di luar batas
  403 `HALANGAN_LOCKED`, tumpang tindih 422 `HALANGAN_OVERLAP`; `end_date`
  boleh kosong. Komponen yang dikecualikan ditolak 422
  `HALANGAN_COMPONENT_EXCLUDED` bila diisi pada tanggal halangan.
- Ringkasan dan statistik pribadi (`GET /yaumiyah/summary`,
  `GET /yaumiyah/stats`, FR-YMY-02/06): hari keanggotaan eligible, hari
  halangan, dan hari terisi; target disesuaikan BR-04/BR-05 (jamaah
  `5 x (eligible - halangan)`, komponen lain dibulatkan sekali); capaian
  mentah disimpan, label tampilan maksimal 100% atau "—" bila tidak dinilai.
  Streak melewati hari halangan tanpa memutus; tidak ada papan peringkat.
- Laporan yaumiyah pembina (`GET /mentoring/reports/yaumiyah`,
  `format=json|xlsx|pdf`): hanya periode Final; periode Sementara ditolak
  409 `PERIOD_NOT_FINAL`. Periode Final dibekukan sebagai snapshot per
  peserta (`report_snapshots`) dan tidak dihitung ulang oleh perubahan
  pengaturan, zona waktu, atau keanggotaan (BR-18); koreksi data sesudah
  Final membuat versi baru "Final (dikoreksi)". BR-19: peserta laki-laki
  menampilkan persentase tepat, peserta perempuan hanya dengan persetujuan
  `exact_percentage` aktif saat tampil/ekspor, selain itu kategori
  `<50%`, `50–79%`, `≥80%`, atau `tidak_dinilai`; ringkasan kelompok berupa
  jumlah orang per kategori. Tabel peserta tanpa kode U, tanggal halangan,
  jumlah hari, pembagi, atau nama admin. Ekspor Excel (2 lembar: "Rekap
  Yaumiyah" dan "Ringkasan Kategori"; sel teks aman dari formula SEC-07) dan
  PDF A4 landscape, tercatat di audit `export_generated`.
- Perintah `php spark ihm:freeze-reports` (PRD Bab 7): pembekuan snapshot
  laporan yaumiyah harian untuk semua periode yang sudah Final, idempoten.
- BR-20: menarik persetujuan `halangan` menghapus permanen seluruh periode
  halangan peserta (satu transaksi, tanpa tanggal di audit), mematikan fitur
  halangan, dan menghitung ulang periode belum Final; snapshot Final tetap.
- Audit log baru: `halangan_period_created`, `halangan_period_updated`,
  `halangan_period_deleted` (tanpa tanggal), dan `report_snapshot_created`.
- `docs/api-openapi.yaml` `1.4.0-fase3`: seluruh path, parameter, skema, dan
  respons Fase 3; `docs/api-openapi.yaml` menjadi rincian resmi tabel kontrak
  PRD Bab 9 yang sudah memuat rute yaumiyah.
- Pengujian: `YaumiyahTest` (22 test) mencakup aturan target, log/kunci
  waktu, konflik versi, idempotensi tilawah, halangan, ringkasan/streak,
  laporan BR-19, snapshot BR-18/BR-20, ekspor Excel/PDF, pembekuan harian,
  dan isolasi cakupan; total suite 178 test.

## [0.2.1] - 2026-12-31

Audit Fase 2: penutupan celah yang terlewat dari PRD v1.1 dan AGENT_PROMPT.

### Diperbaiki

- SEC-09: scan QR dibatasi 10 permintaan per menit per akun (bukan per IP)
  lewat `RateLimiter` (jendela geser di cache aplikasi, memakai jam server).
  Permintaan berlebih dibalas 429 `TOO_MANY_ATTEMPTS` dengan header
  `Retry-After`.
- PO-08: penanda `is_late` kini berarti Hadir dicatat lebih dari 15 menit
  sesudah `start_at` (sebelumnya setiap scan lewat `start_at` dianggap
  terlambat). Persentase kehadiran tidak berubah.
- BR-10: pembagi laporan kehadiran (`sesi_closed`) hanya menghitung sesi
  closed yang tidak dibatalkan di mana pengguna adalah peserta pada tanggal
  sesi (BR-02). Peserta yang bergabung di tengah periode tidak dihitung untuk
  sesi sebelum bergabung (tidak menjadi Alpa atau 0%); peserta yang keluar di
  tengah periode tetap tampil untuk sesi yang diikutinya. Peserta aktif tanpa
  sesi tetap "—".
- Bab 9 (transaksi): scan, izin/sakit, koreksi pembina + log, finalisasi
  sesi, headcount, serta buat/ubah/batal sesi beserta audit log berjalan
  dalam satu transaksi. Finalisasi mengklaim sesi lebih dulu
  (`status = scheduled`) dan memakai insert ignore sehingga aman dijalankan
  bersamaan (BR-09, UAT-17).
- Validasi input: tanggal periode laporan wajib `YYYY-MM-DD` dan
  `period_start <= period_end` (422, sebelumnya tanggal tidak valid memicu
  500); tanggal/jam sesi yang tidak mungkin (mis. `25:99`, `2026-02-30`)
  ditolak 422 (sebelumnya exception atau bergeser hari); alasan koreksi dan
  pembatalan dibatasi 255 karakter; filter `group_id`/`status` daftar sesi
  divalidasi (422).
- FR-MNT-12: `GET /mentoring/sessions/{id}/attendances` menambahkan
  `meta.headcount_summary` (`headcount`, `hadir_count`, `difference`,
  `headcount_label`) agar selisih tampil juga di layar sesi.
- `docs/api-openapi.yaml` `1.2.1-fase2`: 429 pada scan, meta
  `headcount_summary`, dan aturan validasi laporan.
- Pengujian: 8 test tambahan (`MentoringTest` kini 49 test) untuk batas scan,
  ambang terlambat, pembagi laporan per keanggotaan, validasi tanggal/jam,
  batas alasan, ringkasan headcount, dan keamanan sel Excel.

### Ditambahkan (kontrak rute Fase 2 diselaraskan dengan PRD Bab 9)

- Rute `/mentoring/...` untuk pembina dipertahankan sebagai satu-satunya
  kontrak (tanpa alias ganda) dan tabel kontrak PRD Bab 9 diselaraskan dengan
  rute yang berjalan; `docs/api-openapi.yaml` (`1.3.0-fase2`) menjadi rincian
  resmi. Alasan: alias ganda menyulitkan frontend dan pengujian, sedangkan
  payload/kode error scan memang sudah lebih ketat daripada contoh lama PRD
  (404 di luar cakupan sesuai SEC-02, `qr` tunggal berisi session_id + token).
- `POST /api/v1/mentoring/sessions/{id}/finalize`: finalisasi manual pembina,
  hanya sesudah `grace_end_at` lewat; sebelum itu 409 `SESSION_NOT_CLOSED`,
  sesi batal 409 `ALREADY_CANCELLED`, sesi yang sudah closed dijawab 200
  idempoten dengan `absent_created = 0`.
- `GET /api/v1/mentoring/attendance/history`: riwayat kehadiran peserta
  sendiri (filter `status`, paginasi), berisi data sesi dengan waktu lokal.
- `GET /api/v1/cycles`: daftar siklus kelompok dalam cakupan aktor (pembina,
  super admin, peserta) dengan filter `group_id` dan paginasi.
- `POST /api/v1/mentoring/scan` menambahkan `already_recorded` pada `data`.
- Pengujian: 3 test tambahan (`MentoringTest` kini 52 test) untuk
  `already_recorded`, finalisasi manual (fase, idempoten, batal, di luar
  cakupan), dan riwayat kehadiran peserta.

### Diketahui belum dikerjakan (di luar cakupan Fase 2 atau menyusul)

- FR-MNT-09 (kode input pendek manual berkala) dan FR-MNT-13 (lampiran bukti
  izin/sakit) berprioritas P2.
- Label "Final (dikoreksi)" (BR-11) dan pembekuan snapshot (BR-18) menyusul
  bersama Snapshot Laporan Final di Fase 3.

## [0.2.0] - 2026-12-31

Fase 2 - Mentoring: sesi dan siklus otomatis, QR 5 detik, scan kehadiran,
izin/sakit, finalisasi otomatis, headcount fisik, koreksi manual, dan laporan
kehadiran JSON/Excel/PDF.

### Ditambahkan

- Siklus otomatis (BR-03, BR-17) lewat `CycleService`: `end_date` mengikuti
  `mentoring_weekday` kelompok, siklus normal 7 hari. Mengganti hari mentoring
  lewat `PATCH /admin/groups/{id}` mempertahankan siklus berjalan, menghapus
  siklus mendatang yang belum punya snapshot, membuat satu siklus transisi
  1-14 hari sampai hari baru pertama, dan mengikat ulang sesi mendatang.
- CRUD sesi mentoring (FR-MNT-01, 10, 14): buat, daftar, detail, ubah jadwal,
  pemateri, notulensi, dan batal dengan alasan. Status tersimpan hanya
  `scheduled`, `cancelled`, `closed`; fase sesi (`belum_dibuka`, `terbuka`,
  `grace`, `tertutup`) diturunkan dari jam server lewat `SessionPhase`.
  `grace_end_at` = `end_at` + 15 menit.
- QR dinamis 5 detik (FR-MNT-02, BR-07, SEC-08): `GET /mentoring/sessions/{id}/qr`
  mengembalikan `IHM1.<session_id>.<token>` (HMAC-SHA256 12 hex atas
  `session_id:bucket`, bucket 5 detik), menerima bucket sekarang dan sebelumnya,
  dibandingkan dengan `hash_equals`, `Cache-Control: no-store`. `qr_secret`
  tidak pernah dikirim ke klien (termasuk saat create/update/cancel).
- Scan absensi (FR-MNT-03, BR-08, BR-09): `POST /mentoring/scan` untuk Hadir
  tanpa form tambahan; sesi terbuka 30 menit sebelum `start_at` sampai
  `grace_end_at`; lewat `start_at` ditandai terlambat; scan ulang tidak
  menggandakan baris. Perangkat bersama dengan peserta lain ditandai
  `is_flagged` (FR-MNT-06) bila pengaturan `enable_device_flag` aktif.
- Izin atau Sakit (FR-MNT-04): `POST /mentoring/sessions/{id}/excuse`, alasan
  wajib, hanya sampai `grace_end_at`.
- Finalisasi otomatis (FR-MNT-05, 08, 09; UAT-05, UAT-11): sesi yang lewat
  `grace_end_at` ditutup, peserta tanpa baris kehadiran mendapat Alpa beserta
  log, idempoten, sesi batal tidak menghasilkan Alpa dan keluar dari pembagi.
  Dapat dijalankan lewat `php spark ihm:finalize-sessions` (cron).
- Headcount fisik (FR-MNT-11, 12): `PUT /mentoring/sessions/{id}/headcount`,
  selisih headcount - hadir sistem, label "Jumlah belum dikonfirmasi" bila
  headcount belum diisi.
- Koreksi manual pembina (FR-MNT-07, 11): `POST /mentoring/sessions/{id}/attendances/{userId}`
  dengan alasan wajib; setiap perubahan masuk `mentoring_attendance_logs`
  (`old_status`, `new_status`, `note`, `actor_id`) dan dibaca lewat
  `GET /mentoring/attendance-logs/{attendanceId}`.
- Laporan kehadiran (FR-RPT-01, 02, 03, 06; BR-10, BR-11):
  `GET /mentoring/reports/attendance` mengembalikan persentase Hadir / sesi
  `closed` bukan batal, "—" bila tidak ada sesi (bukan 0%), status Sementara atau
  Final, metode, waktu dibuat, dan ringkasan per sesi.
  `GET /mentoring/reports/attendance/export?format=xlsx|pdf` mengunduh Excel
  berlembar Absensi, Rekap Kehadiran, Notulensi (`XlsxWriter` tanpa ekstensi
  zip) atau PDF A4 landscape (dompdf). Hanya lewat endpoint terautentikasi,
  tidak disimpan publik, dan setiap unduhan dicatat di audit_logs
  (`export_generated`).
- Panel "Perlu disapa" (FR-RPT-04, BR-13): `GET /mentoring/reports/needs-greeting`
  menampilkan peserta yang Alpa pada 2 sesi closed terakhir berturut-turut.
- Sisi peserta: `GET /mentoring/my-sessions` dan `GET /mentoring/my-sessions/{id}`
  (khusus kelompoknya, di luar itu 404), tanpa `qr_secret`.
- Audit log Fase 2: `session_created`, `session_updated`, `session_cancelled`,
  `session_finalized`, `attendance_scanned`, `attendance_set`,
  `attendance_corrected`, `headcount_set`, `mentoring_weekday_changed`.
- `docs/api-openapi.yaml` diperbarui ke `1.2.0-fase2` dengan endpoint mentoring.
- Pengujian: 41 unit test Fase 2 (`MentoringTest`) mencakup siklus, fase,
  QR/UAT-03, scan dan scan ulang, perangkat bersama/UAT-04, izin/sakit,
  finalisasi/UAT-05/11, koreksi dan log, headcount, perlu disapa, ganti hari
  mentoring, laporan dan ekspor. Total suite 145 test PHPUnit.

### Keamanan

- SEC-02: semua endpoint mentoring memeriksa cakupan kelompok; objek di luar
  cakupan dibalas 404.
- SEC-08: `qr_secret` (VARBINARY) tidak pernah ikut di respons; token QR hanya
  5 detik dan dihitung dari jam server.
- SEC-11: unduhan laporan tercatat di audit log append-only; log koreksi
  kehadiran tidak dapat diubah lewat API.
- FR-RPT-02: tabel peserta tidak memuat nama admin; ekspor tidak menyimpan
  berkas di ruang publik.
- FR-MNT-13 (lampiran bukti izin/sakit, P2) belum diimplementasikan pada fase
  ini; skema `attendance_attachments` sudah tersedia.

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
