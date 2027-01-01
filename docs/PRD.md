# PRD v1.1 Platform Ibadah Harian dan Monitoring Mentoring

26 Des 2026 · @Bintang

## 1. Status dokumen dan keputusan Product Owner

Dokumen ini adalah versi final v1.1 dan menjadi acuan pengembangan, menggantikan PRD v1.0 (ditetapkan 28 Des 2026). Kewajiban pada kolom Pemblokir tetap harus selesai sebelum pekerjaan terkait dirilis.

| Atribut | Detail |
| --- | --- |
| Versi | 1.1 (revisi hasil audit) |
| Pemilik / penyusun v1.0 | Moh Ilham Dwinanto |
| Status | Final, acuan pengembangan (28 Des 2026); gaya UI dan batas usia diperbarui 30 Des 2026 |
| Platform Fase 1 | Website responsif berbasis PWA |
| Arsitektur | REST API (CodeIgniter 4, MySQL 8 atau MariaDB, utf8mb4) dan frontend PWA |
| Ekspansi | Aplikasi Android/iOS dengan API yang sama; multi-kelompok penuh di UI |

**Cara memakai keputusan.** Kolom “Default kerja” dipakai dalam seluruh dokumen dengan tanda \[PO-xx\]. Yang bertanda diputuskan sudah disetujui; default lainnya berlaku untuk v1.1 dan hanya diubah lewat changelog. “Pemblokir” menyebut pekerjaan yang tidak boleh dimulai atau dirilis sebelum disetujui.

| ID | Keputusan | Default kerja | Pemblokir |
| --- | --- | --- | --- |
| PO-01 | Segmen mahasiswa 18 tahun ke atas, tanpa input umur (diputuskan PO, 30 Des 2026; semula 17 tahun ke atas) | Akun hanya dibuat untuk mahasiswa berumur 18 tahun ke atas; admin memastikannya sebelum membuat atau mengimpor akun (BR-14). Tidak ada persetujuan wali. Risiko: akun orang di bawah 18 tahun yang terlanjur dibuat diproses tanpa persetujuan orang tua | Data peserta nyata |
| PO-02 | Pengendali data dan teks privasi | Diputuskan: tiap pembina/mentor bertanggung jawab atas data dan persetujuan kelompoknya. Menurut PO (30 Des 2026), teks privasi dan pengecekan tanggung jawab hukum sudah diurus | Data peserta nyata |
| PO-03 | Janji pengingat adzan | Diputuskan untuk saat ini: bersuara saat aplikasi terbuka; push best-effort P1 | Pengembangan PRY |
| PO-04 | Satuan rawatib | 0/1 per hari, maksimal 7 per siklus | Skema yaumiyah |
| PO-05 | Tilawah dan Al-Ma’tsurat saat halangan | Diputuskan: tidak dihitung saat halangan | Laporan yaumiyah |
| PO-06 | Data halangan yang dilihat pembina | Diputuskan: persentase tepat dengan persetujuan peserta; hanya periode Final; tanpa tanggal, hari, atau pembagi (BR-19) | Laporan yaumiyah |
| PO-07 | Rumus persentase kehadiran | Hadir ÷ sesi wajib | Laporan kehadiran |
| PO-08 | Status terlambat | Penanda bila scan lebih dari 15 menit setelah mulai; persentase tetap | Tidak |
| PO-09 | Capaian di atas 100% | Ditampilkan maksimal 100% | Tidak |
| PO-10 | Mode siklus MVP | Hanya end\_on\_mentoring | Skema siklus |
| PO-11 | Yaumiyah offline | Tidak; simpan hanya saat online | Tidak |
| PO-12 | Pembulatan target amalan hitungan | Bilangan bulat; bila hasilnya 0, tidak dinilai | Laporan yaumiyah |
| PO-13 | Jendela scan | Dibuka 30 menit sebelum mulai | Tidak |
| PO-14 | Retensi setelah peserta keluar | 24 bulan, lalu dianonimkan | Rilis |
| PO-15 | Password sementara, sesi, rate limit | Lihat FR-AUTH-02 dan 07 | Tidak |
| PO-16 | Skala dan target NFR | Uji 100 scan dalam 30 detik | Uji beban |
| PO-17 | Sumber konten, verifikator, tashih | Diputuskan: API EQuran.id (teks disebut bersumber dari Kemenag). Menurut PO (30 Des 2026), tashih LPMQ, verifikator, dan konfirmasi penyimpanan offline ke EQuran.id sudah diurus; buktinya dicatat di content\_versions (tashih\_ref, license\_ref) sebelum rilis. Pelengkap: AlQuran.cloud untuk pembagian juz (dan tajwid bila layak), dengan atribusi | Rilis konten |
| PO-18 | Perluasan MVP konten Al-Qur’an | Teks dan terjemah P0; tajwid, latin, tafsir, audio P1 | Perencanaan |
| PO-19 | Ukuran tim dan target rilis | Belum ditetapkan | Jadwal |
| PO-20 | Satu angka capaian gabungan | Tidak ada | Tidak |
| PO-21 | Mushaf acuan halaman tilawah | Pengaturan mushaf\_total\_pages, nilai awal diisi super admin | Input tilawah |
| PO-22 | Penyedia jadwal sholat dan Hijriah | Diputuskan: jadwal shalat dari API EQuran.id; sumber kalender Hijriah dipilih developer | Pengembangan PRY |

## 2. Ringkasan produk

Satu PWA yang menggabungkan utilitas ibadah harian dengan mentoring tervalidasi (QR dinamis) dan amalan yaumiyah, di atas REST API yang siap dipakai aplikasi mobile.

### Masalah

- Kebutuhan ibadah dan pencatatan pembinaan tersebar di banyak aplikasi atau rekap manual.
- Amalan harian tidak terhubung dengan bacaan Al-Qur’an dan Al-Ma’tsurat.
- Absensi mandiri rawan titip absen atau salah jadwal.
- Rekap sulit dibuat akurat dan adil, terutama untuk peserta baru atau yang halangan.

### Tujuan

1. **Utilitas ibadah andal:** jadwal sholat metode Kemenag RI lintas zona waktu; Al-Qur’an, do’a, Al-Ma’tsurat, dan tasbih yang dapat dibaca offline.
2. **Validitas kehadiran:** mempersulit titip absen dengan QR dinamis dan konfirmasi jumlah hadir oleh pembina; auto-Alpa yang konsisten.
3. **Pencatatan terpadu dan adil:** bacaan digital tersambung ke yaumiyah, dihitung per siklus mentoring, target disesuaikan secara proporsional.
4. **Efisiensi pembina:** laporan siklus, bulanan, tahunan, dan per kelompok dalam Excel dan PDF tanpa rekap manual.

### Pengguna

| Pengguna | Kebutuhan utama |
| --- | --- |
| Guest | Jadwal dan bacaan tanpa akun |
| Peserta (user) | Absen cepat, mengisi amalan, melihat riwayat sendiri |
| Pembina (admin) | Mengelola sesi dan peserta kelompoknya, laporan |
| Super admin | Mengelola pembina, kelompok, dan pengaturan |

### KPI

Target angka adalah usulan dan diukur setelah dua siklus pertama.

| KPI | Definisi | Target usulan |
| --- | --- | --- |
| Absensi mandiri | Status dari peserta sendiri ÷ seluruh status | ≥ 90% |
| Koreksi manual | Baris dikoreksi ÷ seluruh baris | ≤ 5% |
| Kepatuhan input | Hari terisi ÷ hari eligible | ≥ 70% |
| Waktu rekap | Menit sampai laporan satu siklus jadi | ≤ 5 menit |
| Scan pertama berhasil | Scan sukses pada percobaan pertama | ≥ 95% |

### Di luar cakupan MVP

- Aplikasi mobile native.
- Registrasi mandiri.
- Leaderboard publik.
- Refleksi atau umpan balik setelah scan.
- Antarmuka pengelolaan banyak kelompok. Skema dan otorisasi per kelompok tetap ada sejak Fase 1.
- Mode siklus start\_on\_mentoring \[PO-10\].
- Input yaumiyah offline \[PO-11\].

## 3. Peran dan hak akses

Pembina hanya mengakses kelompok yang ditugaskan kepadanya. Aturan ini berlaku di server untuk setiap endpoint.

| Aksi | Guest | User | Admin / Pembina | Super admin |
| --- | --- | --- | --- | --- |
| Jadwal sholat, countdown, adzan, bacaan, tasbih | Ya | Ya | Ya | Ya |
| Bookmark dan terakhir dibaca | Diminta login | Ya | Ya | Ya |
| Scan, izin, sakit, riwayat kehadiran sendiri | — | Ya | — | — |
| Yaumiyah, target, halangan, statistik sendiri | — | Ya | — | — |
| Buat, impor, reset, nonaktifkan peserta | — | — | Kelompok binaan | Semua |
| Kelola akun admin dan super admin | — | — | — | Ya |
| Kelola kelompok, pindah peserta antarkelompok, penugasan pembina | — | — | — | Ya |
| Kelola app\_settings (termasuk hijri\_offset) | — | — | — | Ya |
| Sesi, QR, notulensi, koreksi kehadiran | — | — | Kelompok binaan | Semua |
| Laporan kehadiran dan ekspor | — | — | Kelompok binaan | Semua |
| Laporan yaumiyah (BR-19) dan ekspor; buka dan tutup keanggotaan | — | — | Kelompok binaan | Semua |
| Log harian, target, dan periode halangan milik peserta | — | Milik sendiri | — | — |
| Tangani permintaan data peserta | — | — | Kelompok binaan | Semua |

- Akun admin dan super admin tidak pernah masuk daftar peserta absensi atau yaumiyah.
- Super admin pertama dibuat lewat perintah server saat instalasi, bukan lewat API publik.
- Akses ke objek di luar cakupan dibalas 404.

## 4. Aturan bisnis dan formula

Bagian ini adalah satu-satunya sumber kebenaran untuk perhitungan. Requirement dan API merujuk ke ID BR.

### BR-01 Waktu

Server menyimpan waktu dalam UTC. Setiap kelompok punya zona waktu (Asia/Jakarta, Asia/Makassar, atau Asia/Jayapura). “Hari ini” untuk yaumiyah, sesi, dan laporan adalah tanggal di zona kelompok. Kota jadwal sholat pilihan pengguna tidak memengaruhinya.

### BR-02 Peserta dan keanggotaan

Peserta pada tanggal d adalah akun berperan user dengan keanggotaan aktif: joined\_date ≤ d ≤ left\_date. Batas inklusif; left\_date kosong berarti masih aktif. Periode tidak boleh tumpang tindih. Pindah kelompok pada tanggal D: keanggotaan lama berakhir D − 1, yang baru mulai D. Keanggotaan tidak boleh dimulai sebelum persetujuan yang diwajibkan tercatat (FR-PRV-01).

### BR-03 Siklus

- Siklus dibuat per kelompok dari mentoring\_weekday, tidak bergantung pada sesi.
- cycle\_end adalah hari mentoring; cycle\_start = cycle\_end − 6, kecuali siklus transisi (BR-17).
- Jika hari mentoring diganti, siklus berjalan diselesaikan. Satu siklus transisi sepanjang 1–7 hari menyusul, sampai hari mentoring baru pertama.
- Sesi terikat pada siklus yang memuat tanggal rencana awalnya. Jadwal ulang tidak memindahkannya.

### BR-04 Hari eligible dan halangan

```latex
\text{eligible} = \sum_{\text{segmen}} \max\bigl(0,\ \min(\text{cycle\_end}, \text{left}) - \max(\text{cycle\_start}, \text{joined}) + 1\bigr)
```

H adalah jumlah tanggal halangan di dalam jendela eligible. Untuk komponen yang dikecualikan, days = eligible − H; selain itu days = eligible. Selalu dikecualikan: jama’ah, qiyamul lail, dhuha, rawatib, puasa. Tilawah dan Al-Ma’tsurat mengikuti app\_settings; keduanya dikecualikan \[PO-05\].

Halangan dicatat per tanggal penuh sebagai periode. Pada tanggal halangan, input baru komponen yang dikecualikan ditolak. Nilai yang sudah dicatat tetap disimpan tetapi tidak dihitung.

### BR-05 Target dan capaian

| Komponen | Input harian | Target disesuaikan |
| --- | --- | --- |
| Jama’ah | Bilangan bulat 0–5 | 5 × days |
| Qiyamul lail, dhuha, puasa | 0 atau 1 | bulatkan(target × days ÷ 7); 0 berarti tidak dinilai \[PO-12\] |
| Rawatib | 0 atau 1 \[PO-04\] | Sama |
| Al-Ma’tsurat pagi, petang | Ya atau tidak | Sama |
| Tilawah | Halaman, 0 sampai mushaf\_total\_pages per hari | target × days ÷ 7, satu desimal |

- Jika days = 0 atau target disesuaikan = 0, capaian ditampilkan “—” dan tidak dihitung.
- capaian = realisasi ÷ target disesuaikan. Tampilan maksimal 100%; angka mentah disimpan \[PO-09\].
- Realisasi hanya dari tanggal eligible; untuk komponen yang dikecualikan, juga bukan tanggal halangan.
- Siklus berjalan dibandingkan dengan target satu siklus penuh dan berlabel Sementara.
- Tidak ada angka gabungan \[PO-20\].
- Target berlaku mulai siklus berikutnya. Target pertama berlaku pada siklus berjalan. Komponen tanpa target bernilai 0, kecuali jama’ah yang selalu 5 × days.

### BR-06 Kunci input

- Log dan entri tilawah diterima hanya bila log\_date ≤ hari\_ini ≤ log\_date + 1 dan peserta aktif pada log\_date.
- Setiap tanggal halangan yang ditambah atau dihapus harus berada di antara batas awal (yang lebih dulu dari awal siklus berjalan dan kemarin) dan hari ini. Periode boleh terbuka (end\_date kosong), dan tanggal mulai yang tidak diubah tidak terkena batas. Hapus entri tilawah mengikuti kunci log. Penghapusan bersifat soft delete, kecuali penarikan persetujuan halangan (BR-20).
- Qiyamul lail dicatat pada tanggal Subuh setelahnya, sehingga dapat diisi mulai 00.00.

### BR-07 Token QR

- bucket = floor(server\_unix\_time ÷ 5).
- token = 12 karakter hex pertama dari HMAC-SHA256 dengan kunci qr\_secret sesi dan pesan session\_id:bucket.
- Server menerima bucket aktif dan bucket − 1, dibandingkan dengan hash\_equals.
- Isi QR: IHM1.session\_id.token. Bukan URL, sehingga hanya dibaca scanner di aplikasi.

### BR-08 Siklus hidup sesi

Status tersimpan hanya scheduled, cancelled, closed. Fase diturunkan dari waktu server. grace\_end\_at = end\_at + 15 menit.

```mermaid
stateDiagram-v2
  [*] --> scheduled
  scheduled --> closed : lewat grace_end_at (finalisasi)
  scheduled --> cancelled : pembina membatalkan
  closed --> cancelled : pembina membatalkan dengan alasan
```

| Fase | Rentang | Yang diterima dari peserta |
| --- | --- | --- |
| Belum dibuka | now < start\_at − 30 menit \[PO-13\] | Izin, sakit |
| Terbuka | start\_at − 30 menit sampai sebelum end\_at | Scan, izin, sakit |
| Grace | end\_at sampai dengan grace\_end\_at | Scan, izin, sakit |
| Tertutup | now > grace\_end\_at atau cancelled | Tidak ada |

### BR-09 Status kehadiran

| Dari | Ke | Oleh |
| --- | --- | --- |
| Kosong | Hadir | Scan peserta; pembina (manual) |
| Kosong | Izin, Sakit (alasan wajib) | Peserta; pembina |
| Kosong | Alpa | Sistem saat finalisasi; pembina |
| Izin atau Sakit | Hadir | Scan; pembina |
| Izin atau Sakit (saling tukar) | Sakit atau Izin | Peserta sebelum tertutup; pembina |
| Hadir | Izin, Sakit, Alpa | Pembina saja |
| Alpa | Status lain | Pembina saja |

Setiap tindakan pembina wajib beralasan dan tercatat. Peserta yang difinalisasi adalah anggota aktif pada tanggal lokal start\_at. Finalisasi idempoten, unik per (session\_id, user\_id). Untuk scan yang berbarengan dengan finalisasi, waktu terima server yang menentukan.

### BR-10 Persentase kehadiran

Hadir ÷ jumlah sesi closed yang tidak dibatalkan di mana pengguna adalah peserta \[PO-07\]. Laporan menampilkan jumlah H, I, S, A, dan terlambat \[PO-08\]. Tanpa sesi: “—”.

### BR-11 Periode laporan

| Laporan | Pengelompokan | Status Final |
| --- | --- | --- |
| Mingguan | Per siklus | Siklus sudah berakhir. Yaumiyah: sesudah cycle\_end + 1 hari pukul 23.59. Kehadiran: juga semua sesi siklus closed atau cancelled |
| Bulanan, tahunan | Kalender: log\_date, dan tanggal lokal start\_at untuk sesi | Setelah semua siklus yang beririsan dengan periode itu berstatus Final |

Selain itu berlabel Sementara. Koreksi setelah final memberi label “Final (dikoreksi)”. Untuk bulanan dan tahunan, target disesuaikan per komponen = jumlah atas semua siklus yang beririsan dari (target siklus × days di irisan ÷ 7), lalu dibulatkan sekali sesuai BR-05. Jama’ah = 5 × total days.

### BR-12 Puasa sunnah

Pengingat Senin–Kamis dan Ayyamul Bidh tidak dikirim selama Ramadhan, pada 1 Syawal, dan pada 10–13 Dzulhijjah. Ayyamul Bidh Dzulhijjah hanya 14–15. Tanggal mengikuti perhitungan Hijriah aplikasi beserta hijri\_offset.

### BR-13 Perlu disapa

Peserta ditampilkan bila Alpa pada 2 sesi closed terakhir berturut-turut. Data yaumiyah dan halangan tidak dipakai (BR-19).

### BR-14 Aktivasi peserta

- Akun peserta baru berstatus menunggu, dengan kelompok tujuan (pending\_group\_id) dan rencana tanggal bergabung. Akun menunggu bisa login, mengganti password, membaca pemberitahuan privasi, dan menyetujui; ia bukan peserta. Akun hanya dibuat untuk mahasiswa berumur 18 tahun ke atas; admin memastikannya sebelum membuat atau mengimpor akun. Umur dan tanggal lahir tidak diminta, dan tidak ada pertanyaan usia saat aktivasi. Bila diketahui pemilik akun belum 18 tahun, admin menonaktifkan akun dan datanya dihapus atas permintaan.
- Pembina kelompok tujuan berwenang atas akun menunggu.
- Begitu peserta menyetujui pemberitahuan privasi, sistem membuat keanggotaan dengan joined\_date = yang paling akhir antara rencana bergabung dan hari persetujuan.

### BR-15 Perubahan keanggotaan

- Admin membuka dan menutup keanggotaan di kelompoknya. Pindah kelompok hanya oleh super admin.
- joined\_date dan left\_date yang baru atau diubah tidak boleh menambah atau mengurangi keanggotaan pada tanggal sesi closed atau tanggal dalam siklus Final di kelompok terkait.
- Menonaktifkan akun pada hari D menutup keanggotaan pada D − 1 (atau pada tanggal sesi closed terakhirnya bila lebih akhir) dalam satu transaksi. Keanggotaan yang belum dimulai dibatalkan.
- Baris kehadiran hanya dihitung bila pengguna adalah peserta pada tanggal lokal sesi.

### BR-16 Beberapa periode dan target

- days dalam satu siklus kelompok adalah jumlah semua segmen keanggotaan pengguna di kelompok itu; pembulatan dilakukan sekali sesudah dijumlahkan.
- Saat pindah kelompok, tiap kelompok melaporkan segmennya sendiri. Log membawa group\_id\_snapshot.
- Target yang dipakai adalah effective\_cycle\_start terbaru yang tidak melewati awal siklus; bila belum ada, target pertama.

### BR-17 Ganti hari mentoring

Dalam satu transaksi: siklus berjalan tetap; semua siklus sesudahnya dibuat ulang (satu transisi lalu pola baru); sesi mendatang dipasang ulang menurut planned\_date. Siklus juga dibuat saat sesi atau log memerlukannya.

### BR-18 Pembekuan laporan

- Saat suatu periode menjadi Final, hasilnya disimpan sebagai snapshot dan tidak dihitung ulang oleh perubahan pengaturan, zona waktu, atau keanggotaan.
- Koreksi pembina sesudahnya membuat versi snapshot baru berlabel Final (dikoreksi). Anonimisasi (FR-PRV-02) tetap diterapkan pada semua versi snapshot.
- Perubahan app\_settings dan zona waktu berlaku mulai siklus berikutnya. Sesi menyimpan zona waktunya.

### BR-19 Tampilan yaumiyah untuk pembina

- Pembina hanya melihat periode Final \[PO-06\].
- Peserta laki-laki: persentase per komponen. Peserta perempuan: persentase tepat bila ia menyetujuinya (persetujuan exact\_percentage); bila tidak atau ditarik, kategori kurang dari 50%, 50–79%, atau 80% ke atas.
- Ringkasan kelompok berupa jumlah orang per kategori, tanpa rata-rata.
- Persentase tepat dapat membuat lama halangan diperkirakan; teks persetujuan harus menjelaskannya.

### BR-20 Penarikan persetujuan dan versi pemberitahuan

| Persetujuan | Siapa yang menarik | Akibat |
| --- | --- | --- |
| Privasi | Peserta | Keanggotaan ditutup, akun dinonaktifkan, dicatat di audit\_logs; pengaktifan kembali memerlukan persetujuan baru |
| Halangan | Peserta | Fitur mati dan seluruh periode halangan dihapus permanen sesudah peringatan (pengecualian dari BR-06 dan soft delete); periode belum Final dihitung ulang; snapshot Final tetap |
| Persentase tepat (exact\_percentage) | Peserta | Pembina hanya melihat kategori untuk semua periode; persetujuan diperiksa saat laporan ditampilkan atau diekspor, bukan saat snapshot dibuat; data dan keanggotaan tidak berubah |

Bila pemberitahuan privasi berubah secara material, pengguna harus menyetujui ulang sebelum memasukkan data baru.

### BR-21 Data kosong dan agregat

- Komponen yang tidak diisi bernilai kosong, bukan 0; dalam capaian dihitung 0. Hari terisi adalah hari eligible dengan minimal satu komponen atau entri tilawah.
- Persentase kehadiran kelompok digabung: total Hadir ÷ total kewajiban. Contoh 3/4 dan 1/2 menjadi 4/6 = 66,7%.

### Contoh acuan

| Kasus | Input | Hasil wajib |
| --- | --- | --- |
| Peserta baru | Siklus 2–8 Januari 2027, bergabung 5 Januari | eligible 4, pembagi jama’ah 20 |
| Keluar tengah siklus | left\_date 4 Januari, 15 jama’ah | 15 ÷ 15 = 100% |
| Halangan 3 hari | Penuh 7 hari | Pembagi jama’ah 20 |
| Tilawah saat halangan | Target 70, halangan 3, baca 24 (target jadi 40) | 60% |
| Target hitungan | Qiyam target 3, days 4, selesai 2 | Target 2, capaian 100% |
| Lintas tahun | 26–31 Desember 5 per hari, 1 Januari 4 | Siklus: 34. Kalender: 30 dan 4 |
| Kehadiran | Hadir, Hadir, Sakit, Alpa | 50% |

## 5. Kebutuhan fungsional dan acceptance criteria

Ada 60 requirement. Acceptance criteria tiap baris ber-ID AC diikuti ID requirement, misalnya AC-FR-AUTH-01. P0 wajib MVP, P1 melengkapi MVP, P2 sesudah MVP.

### Autentikasi dan akun

| ID | Kebutuhan | Prio | Acceptance criteria |
| --- | --- | --- | --- |
| FR-AUTH-01 | Tanpa registrasi publik; akun dibuat satuan atau impor Excel (nama, username unik, gender L/P, kelompok, rencana tanggal bergabung); admin hanya untuk kelompoknya dan hanya untuk mahasiswa 18 tahun ke atas (BR-14) | P0 | Tidak ada endpoint registrasi. Impor menampilkan error per baris dan tidak menyimpan apa pun bila ada baris salah; kelompok di luar binaan ditolak; daftar password sementara dapat diunduh sekali |
| FR-AUTH-02 | Login username dan password; token acak yang dapat dicabut; web memakai cookie HttpOnly, mobile memakai Bearer; idle 14 hari, maksimal 30 hari; 5 gagal per 15 menit per akun dan 100 per IP \[PO-15\] | P0 | Gagal keenam dibalas 429. Token kedaluwarsa atau dicabut dibalas 401 |
| FR-AUTH-03 | must\_change\_password = 1 pada akun baru dan hasil reset | P0 | Selama flag aktif, semua endpoint privat selain me, change-password, logout membalas 403 |
| FR-AUTH-04 | Admin dapat mereset password peserta binaan | P0 | Sesuai FR-AUTH-07; admin tidak bisa mereset admin lain |
| FR-AUTH-05 | Riwayat keanggotaan joined\_date dan left\_date (BR-02) | P0 | Peserta tidak dihitung di luar periodenya; periode tumpang tindih ditolak |
| FR-AUTH-06 | Guest yang menyimpan penanda diminta login; tanpa sinkronisasi otomatis data lokal | P0 | Prompt muncul; setelah login kembali ke ayat yang sama; tidak ada penanda tersimpan otomatis |
| FR-AUTH-07 | Password sementara acak minimal 12 karakter, ditampilkan sekali, berlaku 24 jam untuk reset dan 7 hari untuk akun baru; password baru minimal 8 karakter; hash Argon2id atau bcrypt | P0 | Setelah reset, password dan semua token lama ditolak; password sementara ditolak sesudah masa berlakunya |
| FR-AUTH-08 | Nonaktifkan dan aktifkan akun; peran admin hanya diberikan super admin | P0 | Akun nonaktif tidak bisa login, token tercabut, keanggotaan tertutup (BR-15), tidak menerima Alpa sesudahnya; histori tetap ada |
| FR-AUTH-09 | Super admin mengelola kelompok, keanggotaan, dan penugasan pembina | P0 | Admin tanpa penugasan mendapat daftar kosong; akses kelompok lain dibalas 404 |

### Jadwal sholat dan pengingat

| ID | Kebutuhan | Prio | Acceptance criteria |
| --- | --- | --- | --- |
| FR-PRY-01 | Jadwal metode Kemenag RI dari API jadwal shalat EQuran.id (sumber Bimas Islam Kemenag), metode GET \[PO-22\], disimpan di cache | P0 | Sampel 5 kota di 3 zona selisih maksimal 2 menit dari jadwal Kemenag; semua kabupaten/kota peserta tersedia di API; saat API gagal tampil “Menampilkan jadwal tersimpan” |
| FR-PRY-02 | Pilih provinsi dan kabupaten/kota; Guest tersimpan lokal; zona WIB, WITA, WIT | P0 | Ganti Tegal ke Makassar mengubah jadwal dan countdown, walau zona perangkat tetap |
| FR-PRY-03 | Tanpa jam terkini; countdown ke waktu sholat pertama yang lebih besar dari sekarang; cache bulan ini dan bulan depan | P0 | 31 Desember setelah Isya, offline, countdown menuju Subuh 1 Januari |
| FR-PRY-04 | Adzan bersuara saat aplikasi terbuka, setelah tombol “Aktifkan Suara Adzan” \[PO-03\] | P0 | Dengan aplikasi di depan, audio mulai dalam 5 detik dari waktu sholat; UI menyatakan tidak bersuara saat ditutup |
| FR-PRY-05 | Tanggal Hijriah dengan hijri\_offset −1, 0, +1 yang diatur super admin | P1 | Mengubah offset mengubah tanggal di semua layar |
| FR-PRY-06 | Pengingat H-1 malam puasa Senin–Kamis dan Ayyamul Bidh: banner di aplikasi, dan push bila berlangganan | P1 | Banner muncul H-1 setelah Maghrib pada tanggal yang sah |
| FR-PRY-07 | Pengecualian hari haram puasa dan Ramadhan (BR-12) | P1 | Tidak ada pengingat pada tanggal yang dikecualikan |
| FR-PRY-08 | Notifikasi push best-effort waktu sholat dengan suara bawaan perangkat; iOS memerlukan pemasangan ke Home Screen | P1 | Pelanggan menerima notifikasi pada perangkat uji Android dan iOS; berhenti langganan menghentikannya |

### Al-Qur’an, do’a, dzikir, tasbih

| ID | Kebutuhan | Prio | Acceptance criteria |
| --- | --- | --- | --- |
| FR-QRN-01 | Teks Arab dan terjemah Indonesia standar Kemenag | P0 | 114 surat dan 6236 ayat tampil; checksum sama dengan sumber yang disahkan; data diimpor dari API EQuran.id ke server sendiri (tidak dipanggil saat runtime) dan EQuran.id dicantumkan sebagai sumber |
| FR-QRN-02 | Navigasi per surat dan juz | P0 | Setiap juz dimulai pada ayat yang sesuai tabel pemetaan juz dari AlQuran.cloud (hanya pembagian juz; teks tetap dari EQuran.id) yang dicatat di content\_versions dan disetujui verifikator (dokumentasi API EQuran.id tidak memuat data juz); ada state loading dan error |
| FR-QRN-03 | Do’a dan Al-Ma’tsurat Sughro dan Kubro (pagi, petang), disimpan lokal, struktur merujuk almatsurat.com | P0 | Setiap butir punya sumber dan disetujui verifikator; tidak ada hotlink saat runtime |
| FR-QRN-04 | Tasbih digital dengan teks dan sumber hadits (struktur merujuk tasbih.org/id) | P0 | Hitungan bertahan saat pindah layar; ada reset; setiap dzikir menampilkan sumber |
| FR-QRN-05 | Teks Qur’an, do’a, dzikir, tasbih di IndexedDB dengan content\_version | P0 | Terbuka dalam mode pesawat; versi naik memperbarui data secara utuh saat online |
| FR-QRN-06 | Bookmark dan terakhir dibaca tersimpan privat di server | P0 | Muncul di perangkat lain; pengguna lain tidak dapat membacanya |
| FR-QRN-07 | “Catat ke Yaumiyah” setelah Al-Ma’tsurat; tawaran catat halaman tilawah yang dikonfirmasi pengguna | P1 | Menekan dua kali tidak menggandakan; lompat mundur tidak menghasilkan angka negatif; pada tanggal halangan tombol dan tawaran ini tidak ditampilkan, dan server menolak inputnya (BR-04) |
| FR-QRN-08 | Dark mode, ukuran font Arab, hapus cache offline | P1 | Pilihan tersimpan; hapus cache tidak menghapus data server |
| FR-QRN-09 | Tajwid berwarna, transliterasi, tafsir ringkas, audio murottal CDN \[PO-18\] | P1 | Latin dan tafsir (diimpor dari EQuran.id) ada untuk 6236 ayat; data tajwid dari AlQuran.cloud bila developer memastikan tersedia, cocok dengan teks, dan boleh dipakai, dengan 100 ayat sampel disetujui verifikator; audio diputar dari CDN saat online; sumber berizin tercatat; kegagalan audio menampilkan error dan coba lagi |

### Absensi mentoring

| ID | Kebutuhan | Prio | Acceptance criteria |
| --- | --- | --- | --- |
| FR-MNT-01 | Buat sesi (judul, tanggal, jam mulai dan selesai); sistem mengisi grace\_end\_at dan siklus (BR-03, 08) | P0 | end\_at ≤ start\_at ditolak; siklus benar untuk contoh lintas tahun |
| FR-MNT-02 | QR dinamis 5 detik (BR-07), Cache-Control no-store | P0 | QR berganti tiap 5 detik; hanya pembina kelompok yang bisa memintanya |
| FR-MNT-03 | Scan untuk Hadir tanpa form tambahan | P0 | Screenshot lebih dari 10 detik ditolak; scan detik 4,5 dengan jeda 2 detik diterima; scan ulang tidak menggandakan |
| FR-MNT-04 | Izin atau Sakit dengan alasan wajib sampai grace\_end\_at | P0 | Alasan kosong ditolak 422; setelah tertutup ditolak 409 |
| FR-MNT-05 | Finalisasi otomatis: peserta tanpa status menjadi Alpa (auto\_system, “Tidak mengisi hingga sesi ditutup”) | P0 | end\_at + 10 menit masih bisa absen; lewat 15 menit menjadi Alpa; cron dua kali tidak menggandakan |
| FR-MNT-06 | Penanda kuning bila satu perangkat dipakai lebih dari satu akun pada sesi; tidak memblokir | P0 | Kedua baris is\_flagged = 1; bisa dimatikan lewat enable\_device\_flag |
| FR-MNT-07 | Pemateri, notulensi teks biasa, koreksi status dengan catatan wajib ke log | P0 | Log memuat pelaku, waktu, nilai lama, nilai baru, alasan |
| FR-MNT-08 | Simpan group\_id\_snapshot | P0 | Pindah kelompok tidak mengubah laporan lama |
| FR-MNT-09 | Kode input pendek manual berkala bila kamera gagal | P2 | Kode kedaluwarsa ditolak |
| FR-MNT-10 | Ubah jadwal sebelum closed; batalkan sesi, termasuk yang sudah closed, dengan alasan | P0 | Sesi batal tidak menghasilkan Alpa dan keluar dari pembagi |
| FR-MNT-11 | Transisi status sesuai BR-09, termasuk tandai Hadir manual | P0 | Setiap transisi terlarang ditolak; tandai manual tercatat di log |
| FR-MNT-12 | Pembina mengisi jumlah orang yang hadir fisik; sistem menampilkan selisih | P0 | Selisih tampil di layar sesi dan laporan; bila belum diisi, laporan menulis Jumlah belum dikonfirmasi |
| FR-MNT-13 | Lampiran bukti surat sakit atau izin | P2 | Hanya pemilik dan pembina kelompok bisa mengunduh |
| FR-MNT-14 | Super admin mengganti hari mentoring kelompok (BR-17) | P0 | Tidak ada siklus tumpang tindih atau berlubang; sesi mendatang terpasang ke siklus yang benar; laporan lama tidak berubah |

### Amalan yaumiyah

| ID | Kebutuhan | Prio | Acceptance criteria |
| --- | --- | --- | --- |
| FR-YMY-01 | Catat per log\_date, jumlahkan per siklus (BR-03) | P0 | Total siklus sama dengan jumlah log hariannya |
| FR-YMY-02 | Komponen dan rentang nilai sesuai BR-05 | P0 | Nilai di luar rentang ditolak 422 |
| FR-YMY-03 | Kunci H+1 oleh waktu server (BR-06) | P0 | H dan H−1 diterima; H−2 ditolak 403; tanggal depan ditolak 422 |
| FR-YMY-04 | Peserta mengatur target sendiri; log, target, dan halangan hanya terbaca pemiliknya | P0 | Pembina tidak punya endpoint ke data harian peserta |
| FR-YMY-05 | Mode “Sedang Halangan” untuk gender P; input dikecualikan dinonaktifkan; pembagi disesuaikan (BR-04) | P0 | 3 hari halangan menghasilkan pembagi jama’ah 20 |
| FR-YMY-06 | Statistik dan streak pribadi non-kompetitif; hari halangan netral | P1 | Streak = hari eligible berturut-turut yang terisi, hari halangan dilewati; tidak ada data orang lain |
| FR-YMY-07 | Halangan sebagai periode mulai–selesai, dengan persetujuan terpisah | P0 | Koreksi mundur di luar batas BR-06 ditolak; periode tumpang tindih ditolak |
| FR-YMY-08 | Target berversi per siklus (BR-05) | P0 | Mengubah target tidak mengubah laporan siklus lama |
| FR-YMY-09 | Simpan per kolom dengan row\_version; tilawah sebagai entri dengan idempotency key | P0 | Versi usang dibalas 409; gagal simpan terlihat dan isian tetap di layar |

### Pelaporan

| ID | Kebutuhan | Prio | Acceptance criteria |
| --- | --- | --- | --- |
| FR-RPT-01 | Filter siklus, bulanan, tahunan, dan kelompok (kehadiran dan yaumiyah) | P0 | Total sesuai BR-11; pembina hanya melihat kelompoknya |
| FR-RPT-02 | Excel dan PDF A4 landscape; kehadiran berlembar Absensi, Rekap Kehadiran, Notulensi; yaumiyah mengikuti BR-19 | P0 | Tidak ada kode U, tanggal halangan, jumlah hari, pembagi, atau nama admin di tabel peserta |
| FR-RPT-03 | Ekspor hanya lewat endpoint terautentikasi; tidak disimpan publik | P0 | Tanpa token 401; kelompok lain 404; unduhan tercatat |
| FR-RPT-04 | Panel “Perlu disapa” (BR-13) | P1 | Daftar tidak berubah oleh isian yaumiyah atau halangan |
| FR-RPT-05 | Banner pengumuman yang dikelola pembina atau super admin | P2 | Tampil hanya dalam masa tayang dan pada kelompok sasaran |
| FR-RPT-06 | Persentase kehadiran dan label Sementara atau Final (BR-10, 11) | P0 | Hasil sama dengan contoh acuan; kepala laporan memuat metode dan waktu dibuat |

### Privasi, operasional, konten

| ID | Kebutuhan | Prio | Acceptance criteria |
| --- | --- | --- | --- |
| FR-PRV-01 | Pemberitahuan privasi dan persetujuan berversi, disetujui sendiri oleh pengguna (BR-14) \[PO-01, 02\] | P0 | Akun yang belum menyetujui pemberitahuan privasi tidak menjadi peserta dan tidak bisa mengisi data pribadi; penarikan persetujuan menghasilkan akibat sesuai BR-20. Peserta perempuan dapat memberi dan mencabut persetujuan exact\_percentage (default tidak dicentang) di menu Akun, disertai penjelasan BR-19. Setelah dicabut, pembina melihat kategori untuk semua periode, termasuk yang sudah Final |
| FR-PRV-02 | Permintaan akses, koreksi, pencabutan, penghapusan; retensi \[PO-14\] | P1 | Permintaan ditangani pembina kelompok peserta (super admin dapat membantu) dan selesai dalam 14 hari \[PO-14\]; lewat retensi, nama, username, alasan, dan device\_hash dikosongkan atau diganti |
| FR-OPS-01 | Backup harian terenkripsi ke lokasi terpisah, retensi 30 hari, uji restore | P0 | Restore ke lingkungan bersih berhasil sebelum rilis dan tiap kuartal |
| FR-OPS-02 | Pemantauan cron, API eksternal, error, ruang disk | P1 | Alarm bila finalisasi tidak berjalan 10 menit, API jadwal gagal 3 kali berturut-turut, galat 5xx di atas 5% selama 5 menit, atau disk di atas 80% |
| FR-CNT-01 | Gerbang rilis konten: sumber, izin, verifikator, dan tanda tashih atau konfirmasi tertulis LPMQ \[PO-17\] | P0 | Setiap dataset punya catatan lengkap; tanpa itu tidak dipublikasikan |

## 6. Keamanan dan kebutuhan non-fungsional

### Kontrol keamanan

| ID | Kontrol | Cara uji |
| --- | --- | --- |
| SEC-01 | HTTPS wajib dengan HSTS | HTTP dialihkan; pemindaian TLS lulus |
| SEC-02 | Otorisasi per objek dari identitas token, bukan parameter | Uji negatif lintas peran dan kelompok untuk tiap endpoint privat |
| SEC-03 | Daftar putih field; role, recorded\_by, is\_flagged, group tidak diterima dari peserta | Kiriman field tambahan diabaikan atau ditolak |
| SEC-04 | Cookie Secure, HttpOnly, SameSite=Lax dan token anti-CSRF untuk web | Permintaan tulis tanpa token CSRF ditolak |
| SEC-05 | Escape semua teks pengguna, CSP ketat, tanpa HTML bebas | Payload skrip tampil sebagai teks |
| SEC-06 | Query berparameter; daftar putih filter dan sort | Uji injeksi pada filter laporan |
| SEC-07 | Sel Excel berawalan =, +, -, @ dinetralkan; impor dibatasi .xlsx maksimal 2 MB | Alasan berisi rumus tampil sebagai teks |
| SEC-08 | qr\_secret acak 32 byte per sesi, tidak pernah dikirim ke klien | Periksa semua respons |
| SEC-09 | Scan dibatasi per akun (10 per menit), bukan hanya IP | 100 akun satu IP tidak terblokir |
| SEC-10 | Service Worker tidak menyimpan respons privat; logout membersihkan data lokal | Periksa Cache Storage dan IndexedDB setelah logout |
| SEC-11 | Audit log append-only untuk login gagal, reset, peran, koreksi, ekspor, persetujuan | Tidak ada endpoint ubah atau hapus |
| SEC-12 | Log aplikasi tanpa password, token, alasan sakit, atau data halangan | Tinjau log hasil uji |
| SEC-13 | Prosedur insiden kebocoran data, termasuk pemberitahuan sesuai UU PDP | Dokumen disetujui sebelum rilis |

Risiko yang tersisa: QR masih dapat diteruskan lewat siaran langsung; FR-MNT-12 hanya mendeteksi selisih jumlah. Pembina tidak melihat pembagi, tetapi capaian “—” sepanjang periode masih dapat menimbulkan dugaan.

### Kebutuhan non-fungsional

Angka berstatus usulan \[PO-16\].

| ID | Kriteria | Acceptance criteria |
| --- | --- | --- |
| NFR-01 | Performa QR dan scan | p95 < 500 ms pada uji beban, latensi jaringan simulasi 100 ms |
| NFR-02 | Kapasitas | 100 scan dalam 30 detik tanpa gagal |
| NFR-03 | Performa API lain | p95 < 1 detik, laporan satu bulan < 10 detik |
| NFR-04 | Performa halaman | Konten utama < 2,5 detik pada 4G di ponsel kelas bawah |
| NFR-05 | Availability | 99,5% per bulan; tanpa deploy pada jam mentoring |
| NFR-06 | Offline | Jadwal tersimpan dan bacaan terbuka dalam mode pesawat |
| NFR-07 | Kompatibilitas | Dua versi mayor terakhir Chrome Android dan Safari iOS; iOS minimal 16.4 untuk push |
| NFR-08 | Aksesibilitas | WCAG 2.2 AA pada alur login, scan, yaumiyah, bacaan |
| NFR-09 | Maintainability | Unit test untuk BR-02 sampai BR-11 dengan contoh acuan; lulus di CI |
| NFR-10 | Backup dan recovery | RPO ≤ 24 jam, RTO ≤ 4 jam, diuji (FR-OPS-01) |
| NFR-11 | Waktu server | Selisih NTP < 1 detik |
| NFR-12 | Tampilan | Bersih dan lapang, terinspirasi gaya situs Apple (bab 10, Gaya visual); latar #F5F5F7, kartu putih, satu warna aksen biru; tanpa glassmorphism; tanpa logo, ikon, atau font milik Apple; ditinjau pemilik produk |

## 7. Arsitektur, PWA, dan operasional

Satu aplikasi API monolit dan satu PWA; tanpa microservice, antrean pesan, atau WebSocket.

- **Backend:** CodeIgniter 4, REST di /api/v1, aturan BR dalam lapisan service. Pilih satu database (MySQL 8 atau MariaDB) untuk produksi dan CI. utf8mb4\_unicode\_ci.
- **Frontend:** PWA responsif, Service Worker, IndexedDB, manifest untuk pemasangan ke Home Screen, scanner QR di dalam aplikasi.

### Cache dan offline

| Data | Strategi | Pembaruan |
| --- | --- | --- |
| App shell | Precache Service Worker | Versi build; tawarkan “Muat ulang” |
| Bacaan dan dzikir | IndexedDB per dataset | content\_version dan checksum; tukar setelah unduhan lengkap |
| Jadwal sholat | Bulan ini dan bulan depan per kota | Saat online |
| Preferensi tampilan, hitungan tasbih | Penyimpanan lokal | — |
| Data pribadi, QR, laporan | Tidak di-cache | Selalu online |

Penyimpanan browser dapat terhapus. Aplikasi meminta navigator.storage.persist(), menganjurkan pemasangan ke Home Screen, dan mengunduh ulang bila data hilang. Audio tidak tersedia offline.

### Pengingat

Adzan bersuara berjalan di halaman yang terbuka (FR-PRY-04). Push (FR-PRY-08) dikirim server lewat Web Push dengan kunci VAPID; job tiap menit memilih pelanggan per kota. Waktu kirim tidak dijamin. Sebelum PRY dikerjakan, lakukan spike 2–3 hari pada satu Android dan satu iPhone untuk audio, push, dan scanner kamera.

### Job terjadwal

| Job | Frekuensi | Catatan |
| --- | --- | --- |
| Finalisasi sesi | Tiap 1–5 menit, plus pemeriksaan saat sesi atau laporan dibuka | Idempoten |
| Pembuatan siklus | Harian | 4 siklus ke depan, dan dibuat saat dibutuhkan (BR-17) |
| Prefetch jadwal sholat | Harian | Kota aktif, bulan ini dan depan |
| Pengiriman push (P1) | Tiap menit | Hapus langganan yang mati |
| Backup | Harian | Terenkripsi, lokasi terpisah |
| Retensi (P1) | Harian | FR-PRV-02 |
| Pembekuan laporan | Harian | Snapshot periode yang memenuhi syarat Final (BR-18); idempoten |

### Deployment dan operasional

- Lingkungan dev, staging, produksi; secret di luar repositori.
- Migrasi database otomatis dengan rencana rollback.
- CI menjalankan unit test aturan bisnis dan uji otorisasi.
- Satu server diterima untuk MVP; pemulihan mengandalkan FR-OPS-01.
- Ketergantungan eksternal: penyedia jadwal dan Hijriah, CDN audio, layanan push browser. Masing-masing punya state gagal yang terlihat.
- Konflik simpan: PATCH membawa row\_version; versi usang dibalas 409 beserta data terbaru.

## 8. Model data

Ada 30 tabel: 26 untuk MVP, 4 menyusul bersama fiturnya. Kolom tambahan: users.pending\_group\_id dan planned\_join\_date; mentoring\_sessions.timezone, finalized\_at, cancelled\_at; content\_versions.source, verified\_by, verified\_at; deleted\_at pada tilawah\_entries dan halangan\_periods; effective\_from pada app\_settings (unik bersama key). Kolom komponen yaumiyah boleh kosong, begitu juga halangan\_periods.end\_date. Semua punya id, created\_at, dan updated\_at. Foreign key memakai RESTRICT; akun dinonaktifkan atau dianonimkan, tidak dihapus keras.

| Tabel | Kolom dan constraint kunci | Indeks utama |
| --- | --- | --- |
| users | username unik, name, role (user, admin, super\_admin), gender, password\_hash, must\_change\_password, temp\_password\_expires\_at, deactivated\_at, anonymized\_at | role |
| groups | name, timezone, mentoring\_weekday | — |
| group\_memberships | user\_id, group\_id, joined\_date, left\_date; tanpa tumpang tindih | (group\_id, joined\_date, left\_date) |
| group\_mentors | unik (group\_id, user\_id) | user\_id |
| app\_settings | key, value, effective\_from; unik (key, effective\_from) | — |
| auth\_tokens | user\_id, token\_hash unik, client, last\_used\_at, expires\_at, revoked\_at | user\_id |
| consents | user\_id, type (privacy, halangan, exact\_percentage), version, granted\_at, revoked\_at | (user\_id, type) |
| cities | code unik, province, name, timezone | province |
| prayer\_schedules\_cache | unik (city\_id, date); waktu, source, fetched\_at | — |
| prayer\_preferences | unik user\_id; city\_id | — |
| quran\_surahs | nomor unik, nama, jumlah ayat | — |
| quran\_ayahs | unik (surah, ayah); teks, terjemah, juz, page, kolom P1 untuk tajwid, latin, tafsir, audio | juz |
| dhikr\_items | type (doa, matsurat, tasbih), variant, session, order, teks, hadith\_source, verified\_by | (type, variant, session, order) |
| content\_versions | unik dataset; version, checksum, license\_ref, tashih\_ref, published\_at | — |
| user\_bookmarks | user\_id, ayah\_id, type (bookmark, last\_read); unik; satu last\_read per user | user\_id |
| cycles | group\_id, start\_date, end\_date, is\_transition; unik (group\_id, start\_date) | (group\_id, end\_date) |
| mentoring\_sessions | group\_id, cycle\_id, title, planned\_date, start\_at, end\_at, grace\_end\_at, status, cancel\_reason, qr\_secret, speaker, notes, headcount | (status, grace\_end\_at), (group\_id, start\_at) |
| mentoring\_attendances | unik (session\_id, user\_id); status, reason, recorded\_by, recorded\_at, is\_late, device\_hash, is\_flagged, group\_id\_snapshot | (user\_id, session\_id) |
| mentoring\_attendance\_logs | attendance\_id, actor\_id, old\_status, new\_status, note | attendance\_id |
| yaumiyah\_targets | unik (user\_id, component, effective\_cycle\_start); value | — |
| yaumiyah\_daily\_logs | unik (user\_id, log\_date); jamaah, qiyam, dhuha, rawatib, matsurat\_am, matsurat\_pm, fasting, group\_id\_snapshot, row\_version | (group\_id\_snapshot, log\_date) |
| tilawah\_entries | user\_id, log\_date, pages, source, idempotency\_key; unik (user\_id, idempotency\_key), group\_id\_snapshot | (user\_id, log\_date) |
| halangan\_periods | user\_id, start\_date, end\_date; tanpa tumpang tindih | (user\_id, start\_date) |
| audit\_logs | actor\_id, action, object\_type, object\_id, metadata; append-only | (object\_type, object\_id) |
| push\_subscriptions (P1) | endpoint unik, user\_id atau kosong, city\_id, keys | city\_id |
| data\_requests (P1) | user\_id, type, status, resolved\_by | status |
| announcements (P2) | group\_id, body, starts\_at, ends\_at | (group\_id, ends\_at) |
| privacy\_notices | version unik, body, is\_material, published\_at | published\_at |
| report\_snapshots | group\_id, user\_id, period\_type, period\_start, version, payload, finalized\_at; unik (group\_id, user\_id, period\_type, period\_start, version) | (group\_id, period\_type, period\_start) |
| attendance\_attachments (P2) | attendance\_id, storage\_key, mime, size, uploaded\_by | attendance\_id |

**Relasi inti.** groups 1–N memberships, mentors, cycles, sessions. sessions 1–N attendances 1–N attendance\_logs. users 1–N memberships, attendances, daily\_logs, tilawah\_entries, targets, halangan\_periods, consents, tokens.

**Settings awal.** hijri\_offset = 0, halangan\_excludes\_tilawah = 1, halangan\_excludes\_matsurat = 1, enable\_device\_flag = 1, mushaf\_total\_pages (diisi sebelum yaumiyah dibuka). Nilai cycle\_mode tetap end\_on\_mentoring dan tidak disimpan sebagai pilihan.

## 9. Kontrak REST API

Semua rute berawalan /api/v1. Kontrak rinci (skema, kode error, contoh) ada di `docs/api-openapi.yaml`; tabel ini ringkasan rute yang berlaku.

**Konvensi.** Sukses: objek data, dan meta untuk daftar. Gagal: code, message, fields, request\_id. Daftar memakai page, per\_page (maksimal 100), sort, dan filter terdaftar. Status: 401 belum login, 403 dilarang atau terkunci, 404 tidak ada atau di luar cakupan, 409 konflik atau tertutup, 422 input salah, 429 terlalu sering.

| Metode dan rute | Akses | FR |
| --- | --- | --- |
| GET /cities, /prayer-schedules | Publik | PRY-01–03 |
| GET /calendar/hijri, /calendar/fasting | Publik | PRY-05–07 |
| GET /quran/surahs, /quran/surahs/{id}, /quran/juz/{n} | Publik | QRN-01, 02, 09 |
| GET /content/dhikr?type= | Publik | QRN-03, 04 |
| GET /meta/version | Publik | QRN-05 |
| POST /auth/login, /auth/logout, /auth/change-password | Publik atau login | AUTH-02, 03, 07 |
| GET /me; POST /me/consents; DELETE /me/consents/{type} | Login | AUTH-03, PRV-01, YMY-07 |
| GET, POST /me/data-requests | Login | PRV-02 |
| PUT /me/prayer-preference | Login | PRY-02 |
| GET, POST /bookmarks; DELETE /bookmarks/{id}; PUT /bookmarks/last-read | Login | QRN-06 |
| POST, DELETE /push/subscriptions | Publik atau login | PRY-06, 08 |
| GET /announcements | Login | RPT-05 |
| GET /mentoring/my-sessions, /mentoring/my-sessions/{id}; GET /mentoring/attendance/history | User | MNT-03, 04 |
| POST /mentoring/scan; POST /mentoring/sessions/{id}/excuse | User | MNT-03, 04, 06 |
| POST /mentoring/attendance/code, /mentoring/attendance/{id}/attachment | User | MNT-09, 13 (P2) |
| GET, PUT /yaumiyah/targets | User | YMY-04, 08 |
| GET /yaumiyah/logs; PATCH /yaumiyah/logs/{date} | User | YMY-01–03, 09 |
| POST /yaumiyah/tilawah; DELETE /yaumiyah/tilawah/{id} | User | YMY-02, 09, QRN-07 |
| GET, POST /yaumiyah/halangan; PATCH, DELETE /yaumiyah/halangan/{id} | User P | YMY-05, 07 |
| GET /yaumiyah/summary, /yaumiyah/stats | User | YMY-01, 06 |
| GET, POST /admin/users; GET, PATCH /admin/users/{id}; POST /admin/users/import | Admin | AUTH-01, 05 |
| POST /admin/users/{id}/reset-password, /deactivate, /reactivate | Admin | AUTH-04, 07, 08 |
| GET, POST, PATCH /admin/groups; POST, PATCH memberships; PUT mentors | Super admin | AUTH-05, 09 |
| GET, PUT /admin/settings | Super admin | PRY-05 |
| GET, PATCH /admin/data-requests | Admin (kelompok binaan); super admin | PRV-02 |
| GET, POST /mentoring/sessions; GET, PATCH /mentoring/sessions/{id}; POST /mentoring/sessions/{id}/cancel, /mentoring/sessions/{id}/finalize | Admin | MNT-01, 05, 07, 10 |
| GET /mentoring/sessions/{id}/qr; GET /mentoring/attendance-logs/{attendanceId} | Admin | MNT-02, 07 |
| GET /mentoring/sessions/{id}/code | Admin | MNT-09 (P2) |
| PUT /mentoring/sessions/{id}/headcount | Admin | MNT-12 |
| GET /mentoring/sessions/{id}/attendances; POST /mentoring/sessions/{id}/attendances/{userId} | Admin | MNT-07, 11 |
| GET /mentoring/attendances/{id}/attachment | Admin | MNT-13 (P2) |
| GET /mentoring/reports/attendance, /mentoring/reports/attendance/export (format=xlsx, pdf); GET /mentoring/reports/yaumiyah (format=json, xlsx, pdf) | Admin | RPT-01–03, 06 |
| GET /mentoring/reports/needs-greeting | Admin | RPT-04 |
| POST, PATCH /admin/announcements | Admin | RPT-05 |
| GET /privacy-notice; POST /admin/privacy-notices (super admin) | Publik; super admin | PRV-01 |
| GET /admin/my-groups; GET /cycles | Admin; login | RPT-01, YMY-01 |
| POST /admin/users/{id}/memberships, /memberships/close | Admin | AUTH-05, PRV-01 |
| PUT /admin/users/{id}/role; field role ditolak di rute lain | Super admin | AUTH-08 |
| PATCH /admin/groups/{id} (termasuk field mentoring_weekday) | Super admin | MNT-14 |

Endpoint Admin juga dapat dipakai super admin. Rute bertanda (P2) baru tersedia setelah FR-MNT-09 dan FR-MNT-13 dikerjakan. Peserta mengunduh lampirannya sendiri lewat GET /mentoring/attendance/{id}/attachment.

**Contoh scan**

```json
POST /api/v1/mentoring/scan
{ "qr": "IHM1.41.9f2c51ab07de", "device_hash": "<64 karakter hex SHA-256 perangkat>" }

200 { "data": { "status": "hadir", "is_late": false, "already_recorded": false } }
404 { "code": "NOT_FOUND" }         // sesi di luar cakupan peserta (SEC-02)
409 { "code": "SESSION_NOT_OPEN" }  // belum dibuka atau sudah tertutup
422 { "code": "INVALID_QR" }        // QR kedaluwarsa atau tidak valid
429 { "code": "TOO_MANY_ATTEMPTS" } // lebih dari 10 scan per menit per akun (SEC-09)
```

`qr` sudah memuat `session_id` dan token 5 detik dalam format `IHM1.<session_id>.<token>`, sehingga `session_id` dan `token` tidak dikirim terpisah. `install_id` tidak dipakai; klien mengirim `device_hash` (hash perangkat, bukan ID mentah) untuk penanda perangkat bersama (FR-MNT-06).

**Contoh simpan yaumiyah**

```json
PATCH /api/v1/yaumiyah/logs/2027-01-05
{ "row_version": 3, "jamaah": 4, "matsurat_am": true }

200 { "data": { "log_date": "2027-01-05", "row_version": 4 } }
403 { "code": "LOG_LOCKED" }
409 { "code": "VERSION_CONFLICT", "data": { "log_date": "2027-01-05", "row_version": 5, "jamaah": 3, "matsurat_am": false } }
422 { "code": "FUTURE_DATE" }
```

Log yang belum ada dibuat dengan row\_version 0. Operasi multi-baris (impor, finalisasi, koreksi beserta log) berjalan dalam satu transaksi. Scan ulang mengembalikan hasil pertama.

## 10. UI/UX

Navigasi peserta: Beranda, Qur’an, Dzikir, Amalan, Akun. Tombol Scan muncul di Beranda saat sesi terbuka. Pembina mendapat menu Sesi, Peserta, Laporan.

| Perjalanan | Ketentuan |
| --- | --- |
| Guest pertama kali | Pilih kota sekali; bacaan langsung tersedia |
| Login pertama | Ganti password, baca privasi dan setujui, petunjuk pasang ke Home Screen |
| Scan | Scanner di aplikasi; petunjuk bila izin kamera ditolak; anjuran lapor pembina bila gagal |
| Yaumiyah | Satu layar, tab Hari ini dan Kemarin, simpan otomatis saat online, batas kunci terlihat |
| Halangan | Bahasa netral, tanggal mulai dan selesai, pengingat setelah 15 hari tanpa mengakhiri otomatis. Persetujuan persentase tepat berupa saklar terpisah di menu Akun, dapat dicabut kapan saja |
| Qiyamul lail | Keterangan bahwa dicatat pada tanggal Subuh |
| Layar QR pembina | Layar penuh, layar tetap menyala, jumlah hadir langsung, peringatan bila offline |
| Laporan | Pratinjau, label Sementara atau Final |

- Setiap layar punya state loading, kosong, error dengan coba lagi, offline, sukses, dan terkunci.
- Kontras diuji pada mode terang dan gelap; warna tajwid punya legenda dan tidak menjadi satu-satunya penanda.
- Teks Arab dapat diperbesar sampai 200%; target sentuh minimal 44 × 44 px.
- Streak dapat disembunyikan, tanpa pesan menyalahkan.

### Gaya visual

Arahan Product Owner 30 Des 2026: tampilan dibuat seperti situs web Apple, yaitu bersih, lapang, dan fokus pada isi. Yang diambil hanya prinsip gayanya. Logo, ikon, gambar, dan font milik Apple tidak dipakai.

| Elemen | Ketentuan |
| --- | --- |
| Latar halaman | #F5F5F7; kartu dan tabel #FFFFFF |
| Teks | Utama #1D1D1F; sekunder #6E6E73 |
| Warna aksen | #0071E3 untuk tombol utama (teks putih); #0066CC untuk tautan dan menu aktif |
| Tombol | Berbentuk lonjong; tombol sekunder abu muda #E8E8ED |
| Kartu | Tanpa garis tepi, sudut 18 px |
| Isian | Garis #D2D2D7, sudut 12 px |
| Huruf | Font bawaan perangkat (-apple-system, BlinkMacSystemFont, Segoe UI, system-ui); judul tebal |
| Navigasi | Bar bawah terang untuk peserta dan pembina; panel samping untuk layar admin |

- Acuan susunan layar: [wireframe 29 layar](https://claude.ai/artifact/BZHEkrFTDn7P85pyMnLZcF). Wireframe memakai teks placeholder dan bukan desain akhir.
- Ketentuan warna di atas untuk mode terang. Warna mode gelap ditetapkan pada tahap desain dan tetap harus memenuhi uji kontras.

## 11. Skenario uji penerimaan

Skenario ujung ke ujung ini melengkapi acceptance criteria per requirement.

| ID | Skenario | Hasil yang diharapkan | FR |
| --- | --- | --- | --- |
| UAT-01 | Ganti Tegal ke Makassar; 23.30 setelah Isya | Jadwal berubah; countdown ke Subuh besok; tanpa jam terkini | PRY-02, 03 |
| UAT-02 | Guest membaca offline lalu menekan terakhir dibaca | Bacaan terbuka; prompt login; tidak ada sinkronisasi | AUTH-06, QRN-05 |
| UAT-03 | Screenshot QR 11 detik; scan detik 4,5 jeda 2 detik | Ditolak; diterima | MNT-03 |
| UAT-04 | Dua akun scan dari satu ponsel | Keduanya tercatat dan bertanda kuning | MNT-06 |
| UAT-05 | Belum absen pada selesai + 10 menit, lalu lewat + 15 | Masih bisa; kemudian Alpa. Koreksi ke Izin tercatat di log | MNT-05, 07 |
| UAT-06 | Simpan H, H−1, H−2, dan besok | Diterima, diterima, 403, 422 | YMY-03 |
| UAT-07 | Peserta A halangan 3 hari dalam siklus penuh; peserta B bergabung hari ke-4 | Pembagi jama’ah A dan B masing-masing 20; B tidak mendapat Alpa atau 0% sebelum bergabung | YMY-05, AUTH-05 |
| UAT-08 | content\_version dinaikkan | Perangkat online memperbarui data | QRN-05 |
| UAT-09 | Unduh laporan tanpa token, lalu pembina kelompok lain | 401; 404 | RPT-03 |
| UAT-10 | Ekspor yaumiyah berisi peserta halangan | Persentase tepat; perempuan tanpa persetujuan exact\_percentage tampil kategori; hanya periode Final; tanpa U, tanggal, atau pembagi | RPT-02 |
| UAT-11 | Sesi libur dibatalkan lalu job jalan | Tidak ada Alpa | MNT-10 |
| UAT-12 | Halangan sepanjang siklus | Capaian “—” tanpa error | YMY-05 |
| UAT-13 | Dua perangkat menyimpan hari yang sama | Versi usang mendapat 409 | YMY-09 |
| UAT-14 | Reset password peserta yang sedang login | Sesi lama 401; wajib ganti password | AUTH-07 |
| UAT-15 | Akun belum menyetujui pemberitahuan privasi | Tidak masuk daftar peserta | PRV-01 |
| UAT-16 | Laporan lintas tahun dari contoh acuan | Siklus 34; kalender 30 dan 4 | RPT-01 |
| UAT-17 | Scan bersamaan dengan finalisasi | Satu baris; status konsisten dengan waktu terima | MNT-05 |
| UAT-18 | Restore backup ke server bersih | Data dan login berfungsi | OPS-01 |
| UAT-19 | Ganti hari mentoring saat ada sesi 6 minggu ke depan | Siklus tanpa tumpang tindih; sesi terpasang ulang; laporan Final tetap | MNT-14 |
| UAT-20 | Sesi ditutup tanpa pembina mengisi jumlah hadir | Laporan menulis Jumlah belum dikonfirmasi | MNT-12 |
| UAT-21 | Akun baru login, lalu peserta menyetujui pemberitahuan privasi | Sebelum persetujuan bukan peserta; sesudahnya keanggotaan aktif otomatis | AUTH-01, PRV-01 |
| UAT-22 | Hapus entri tilawah H−2 dan halangan bulan lalu | 403; laporan Final tetap | YMY-07, 09 |

## 12. Traceability

Acceptance criteria tiap FR ada di bagian 5 dan endpoint di bagian 9. Tabel ini menghubungkan tujuan, aturan, dan data.

| Kelompok FR | Tujuan | Aturan | Tabel | Uji |
| --- | --- | --- | --- | --- |
| AUTH-01–04, 07, 08 | 2, 4 | — | users, auth\_tokens, audit\_logs | UAT-14 |
| AUTH-05, 09 | 3, 4 | BR-02 | group\_memberships, group\_mentors, groups | UAT-07, 09 |
| AUTH-06 | 1 | — | user\_bookmarks | UAT-02 |
| PRY-01–03 | 1 | BR-01 | cities, prayer\_schedules\_cache, prayer\_preferences | UAT-01 |
| PRY-04, 08 | 1 | — | push\_subscriptions | Spike, AC |
| PRY-05–07 | 1 | BR-12 | app\_settings, push\_subscriptions | AC |
| QRN-01–05, 09 | 1 | — | quran\_surahs, quran\_ayahs, dhikr\_items, content\_versions | UAT-02, 08 |
| QRN-06, 08 | 1 | — | user\_bookmarks | AC |
| QRN-07 | 3 | BR-06 | yaumiyah\_daily\_logs, tilawah\_entries | AC |
| MNT-01, 10 | 2 | BR-03, 08 | cycles, mentoring\_sessions | UAT-11 |
| MNT-02, 03, 06, 09 | 2 | BR-07, 08 | mentoring\_sessions, mentoring\_attendances | UAT-03, 04 |
| MNT-04, 05, 07, 11, 13 | 2, 4 | BR-09 | mentoring\_attendances, mentoring\_attendance\_logs | UAT-05, 17 |
| MNT-08, 12 | 2, 4 | BR-02 | mentoring\_attendances, mentoring\_sessions | AC |
| YMY-01–03, 09 | 3 | BR-03, 05, 06 | yaumiyah\_daily\_logs, tilawah\_entries, cycles | UAT-06, 13 |
| YMY-04, 08 | 3 | BR-05 | yaumiyah\_targets | AC |
| YMY-05, 07 | 3 | BR-04, 06 | halangan\_periods, consents, app\_settings | UAT-07, 12 |
| YMY-06 | 3 | BR-04 | yaumiyah\_daily\_logs | AC |
| RPT-01–03, 06 | 4 | BR-10, 11 | attendances, daily\_logs, targets, audit\_logs | UAT-09, 10, 16 |
| RPT-04, 05 | 4 | BR-13 | attendances, daily\_logs, announcements | AC |
| PRV-01, 02 | 3, 4 | BR-02 | consents, data\_requests, users | UAT-15 |
| OPS-01, 02 | 4 | — | — (infrastruktur) | UAT-18 |
| CNT-01 | 1 | — | content\_versions, dhikr\_items | AC |
| MNT-14 | 2, 3 | BR-03, 17 | groups, cycles, mentoring\_sessions | UAT-19 |
| Aturan lintas modul | 3, 4 | BR-14–16, 18–21 | privacy\_notices, report\_snapshots | UAT-10, 21, 22 |

## 13. Roadmap dan risiko

Mentoring dan yaumiyah dikerjakan sebelum konten ibadah agar nilai inti diuji lebih dulu. Jadwal kalender menunggu PO-19.

| Fase | Isi | Dependency | Exit criteria |
| --- | --- | --- | --- |
| 0. Keputusan | PO pemblokir, spike audio, push, kamera; mulai pengurusan izin konten | — | Default disetujui atau diubah |
| 1. Fondasi | AUTH, PRV-01, kelompok, audit, CI, OPS-01, OpenAPI | Fase 0 | Uji akses lintas peran pada endpoint akun dan kelompok; UAT-14, 15, 18, 21 lulus |
| 2. Mentoring | MNT P0, laporan kehadiran | Fase 1 | UAT-03–05, 09, 11, 17, 19, 20; uji lapangan 2 sesi |
| 3. Yaumiyah | YMY, laporan yaumiyah | Fase 1; siklus dari Fase 2 | UAT-06, 07, 10, 12, 13, 16, 22 |
| 4. Ibadah dan PWA | PRY, QRN P0, offline, pintasan catat | PO-17, PO-22 | UAT-01, 02, 08; FR-CNT-01 |
| 5. Pengerasan | Uji beban, keamanan, aksesibilitas, perangkat nyata; P1 tersisa | Fase 1–4 | NFR lulus; tidak ada cacat Critical atau High |
| 6. Ekspansi | P2, UI multi-kelompok, mobile | Rilis stabil | Histori laporan utuh |

| Risiko | Level | Mitigasi |
| --- | --- | --- |
| Akun terlanjur dibuat untuk orang di bawah 18 tahun, atau teks privasi belum terbit; PP 33/2026 berlaku 16 Januari 2027 | High | Admin memastikan usia sebelum membuat akun; akun dinonaktifkan bila diketahui; teks privasi terbit sebelum data nyata masuk |
| Izin atau tashih konten menunda Fase 4 | High | Ajukan di Fase 0; fase lain tidak bergantung padanya |
| Push atau audio tidak sesuai harapan pengguna | Medium | Spike; batasan tertulis di UI |
| Lingkup 60 requirement terlalu besar untuk tim kecil | High | Rilis bertahap; P2 ditunda |
| Titip absen lewat relay QR | Medium | FR-MNT-12 |
| Penyedia jadwal berubah atau mati | Medium | Cache dua bulan; penyedia cadangan |

## 14. Changelog dari v1.0

### Temuan Critical dan High

| Temuan audit | Perubahan di v1.1 |
| --- | --- |
| C-01 password default | Password sementara acak, kedaluwarsa, cabut sesi (FR-AUTH-04, 07) |
| C-02 adzan latar belakang | Dipisah: adzan saat terbuka (PRY-04) dan push best-effort (PRY-08) |
| H-01 kunci H+1 | log\_date ≤ hari ini ≤ log\_date + 1, zona kelompok (BR-01, 06) |
| H-02 pembagi | left\_date, batas inklusif, pembagi nol, pengecualian per komponen (BR-04, 05) |
| H-03 kehadiran dan periode | BR-10, 11 dan FR-RPT-06 |
| H-04 sesi batal | Status cancelled, ubah jadwal (FR-MNT-10) |
| H-05 relay QR | Klaim tujuan 2 disesuaikan; konfirmasi jumlah hadir (FR-MNT-12) |
| H-06 cakupan pembina | group\_mentors sejak Fase 1 (FR-AUTH-09) |
| H-07 privasi halangan | Kode U dihapus; pembina melihat periode Final; persentase tepat peserta perempuan hanya dengan persetujuannya (BR-19) |
| H-08 persetujuan | FR-PRV-01, 02; SEC-13 |
| H-09 tashih dan lisensi | Gerbang rilis FR-CNT-01 |
| H-10 skema | Dari 14 menjadi 30 tabel |
| H-11 token | Token dapat dicabut (FR-AUTH-02) |
| H-12 konflik | row\_version dan idempotency (FR-YMY-09) |
| H-13 backup | FR-OPS-01 |

### Requirement

- **Baru:** AUTH-07–09; PRY-07, 08; QRN-09; MNT-10–14; YMY-07–09; RPT-06; PRV-01, 02; OPS-01, 02; CNT-01.
- **Dipecah:** tajwid, latin, tafsir, audio keluar dari QRN-01 menjadi QRN-09 (P0 menjadi P1, \[PO-18\]); lampiran surat keluar dari MNT-09 menjadi MNT-13; push keluar dari PRY-04 menjadi PRY-08.
- **Dipertahankan intinya:** AUTH-06, QRN-05, 06, 08, MNT-06, 08, RPT-03.

### Perubahan perilaku yang perlu diketahui pemilik produk

- Pembina tidak lagi melihat data harian yaumiyah. v1.0 mengizinkan pembina berwenang melihatnya.
- Nilai pada tanggal halangan tidak dipaksa 0; nilai lama disimpan dan tidak dihitung.
- Halangan boleh dikoreksi mundur sampai awal siklus berjalan, lebih longgar dari H+1. Ini menyelesaikan dua saran audit yang saling bertentangan.
- Usul audit tentang koreksi yaumiyah oleh pembina tidak diambil karena bertentangan dengan privasi di atas.
- Mode start\_on\_mentoring ditunda.
- hijri\_offset diatur super admin.
- Super admin aktif sejak MVP.
- Urutan roadmap: mentoring dan yaumiyah sebelum konten ibadah.
- Target hitungan dibulatkan ke bilangan bulat (v1.0 satu desimal), tampilan capaian dibatasi 100%, dan target baru berlaku mulai siklus berikutnya. Scan dibuka 30 menit sebelum mulai dan ada penanda terlambat. Admin kehilangan akses terbatas ke pengelolaan grup dan pengaturan global. Favorit digabung ke bookmark. Konfirmasi jumlah hadir menjadi wajib MVP. Panel Early Warning berganti label “Perlu disapa” dan hanya memakai kehadiran; pemicu dari yaumiyah dihapus karena dapat membocorkan halangan. Segmen mahasiswa dengan tanggal lahir dan umur tidak dikumpulkan (batas usia diubah setelah finalisasi, lihat di bawah). Keputusan PO 27 Des 2026: tilawah dan Al-Ma’tsurat tidak dihitung saat halangan; pembina melihat persentase tepat dengan persetujuan peserta; tanggung jawab data pada pembina; sumber Al-Qur’an dari Kemenag; jadwal sholat dari layanan eksternal. Sumber teks Al-Qur’an kemudian ditetapkan: API EQuran.id (teks dan jadwal shalat), dilengkapi AlQuran.cloud untuk pembagian juz dan calon data tajwid.

### Perubahan setelah finalisasi

- 30 Des 2026: arahan gaya UI diganti. Semula minimalis seperti mushaf cetak dengan latar hangat (#FAF7F2 atau #F4EFEA), menjadi bersih ala situs Apple (NFR-12 dan bab 10). Fitur, aturan bisnis, dan alur tidak berubah.

* 30 Des 2026: segmen dinaikkan dari 17 menjadi 18 tahun ke atas, dan seluruh mekanisme persetujuan wali dihapus (formulir, penanda akun, status menunggu wali, data dan endpoint terkait; BR-14, BR-20, FR-AUTH-01, FR-PRV-01). Kewajiban teks privasi, cek hukum, tashih, verifikator, dan konfirmasi EQuran.id menurut PO sudah diurus.

## 15. Hasil audit ulang

Draf v1.1 diperiksa dua kali oleh peninjau AI terpisah yang tidak ikut menulisnya. Ini bukan pengganti tinjauan manusia, penasihat hukum (PDP), atau pembina syariah.

### Putaran 1: 28 temuan (1 Critical, 11 High, 12 Medium, 4 Low)

| Tema | Penyelesaian di dokumen |
| --- | --- |
| Critical: pendaftaran peserta anak macet (persetujuan dan keanggotaan saling menunggu) | Status akun menunggu (BR-14, UAT-21) |
| Impor tanpa kelompok, nonaktif tanpa menutup keanggotaan, tanggal keanggotaan mundur, peran | FR-AUTH-01, BR-15, endpoint peran |
| Kebocoran halangan lewat persentase dan laporan sementara | BR-19 |
| Penarikan persetujuan, penghapusan yang melewati kunci | BR-06, BR-20, UAT-22 |
| Siklus, ganti hari mentoring, pengaturan dan laporan Final yang bisa berubah | BR-16 sampai BR-18, FR-MNT-14 |
| Data kosong, agregat, tabel, endpoint, AC yang tidak teruji, perubahan yang belum dicatat | BR-21, bagian 8, 9, 11, 13, 14 |

Peninjau juga memeriksa bahwa contoh hitung di bagian 4 benar.

### Putaran 2: 12 temuan (0 Critical, 5 High, 5 Medium, 2 Low)

Sisa kontradiksi antara teks lama dan aturan baru: panel Perlu disapa masih memakai yaumiyah, data halangan yang dicabut masih tersimpan, kunci unik app\_settings, hak keanggotaan di matriks peran, dan akibat penarikan persetujuan, ditambah tujuh hal yang lebih kecil. Kedua belas perbaikan sudah diterapkan. Cek akhir berikutnya menemukan 10 hal; sembilan diperbaiki, dan pengaturan pengecualian halangan sengaja dipertahankan. Perbaikan setelah cek akhir **belum diperiksa ulang** oleh peninjau terpisah.

Pemeriksaan putaran 2 juga mencatat 60 requirement fungsional dan 30 tabel (26 untuk MVP).

### Yang masih terbuka

- Usulan di bagian 1 yang belum disetujui masih berlaku sebagai default. PO-01 dan PO-02 sudah diputuskan. Sejak 30 Des 2026 segmen menjadi 18 tahun ke atas sehingga persetujuan wali tidak lagi berlaku; temuan terkait wali di atas adalah catatan sejarah.
- PO-06 diputuskan: persentase tepat dengan persetujuan peserta, hanya periode Final. PO-19 (ukuran tim dan target rilis) belum diputuskan.
- Panel Perlu disapa kini hanya memakai kehadiran. Product Owner perlu menyetujui hilangnya pemicu yaumiyah.
- Risiko sisa: persentase tepat dapat membuat lama halangan diperkirakan.
