# Ibadah Mentoring

Platform ibadah harian dan monitoring mentoring untuk mahasiswa berumur 18 tahun ke atas.
Website responsif berbasis PWA di atas REST API.

Status: tahap persiapan (PRD v1.1 final, belum ada kode).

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
| Database | MySQL 8 atau MariaDB (pilih satu), utf8mb4 |
| Frontend | PWA (Service Worker, IndexedDB, scanner QR) |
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

Diisi developer setelah kode pertama masuk.

## Aturan kerja

- Jangan commit password, API key, kunci VAPID, atau file `.env`.
- Jangan commit data peserta asli, backup database, atau file Excel impor.
- Kerjakan perubahan di branch terpisah, lalu gabungkan ke `main` lewat Pull Request.
- Perubahan kebutuhan dicatat di PRD.

## Hak cipta

Proyek privat. Tidak boleh disalin atau disebarkan tanpa izin pemilik.
