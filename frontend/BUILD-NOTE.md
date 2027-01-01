# Catatan lingkungan build

`vite build` di folder ini gagal dengan kode keluar `-1073740791` (0xC0000409)
bila path proyek mengandung karakter non-ASCII. Di mesin pengembang saat ini
path-nya `...\OneDrive\ƒhƒLƒ…ƒƒ“ƒ`E\Projek Ibadah Mentoring\...` sehingga
perintah build berhenti di tahap `rendering chunks` tanpa pesan galat.

Yang sudah dipastikan lewat percobaan:

- Sumber dan konfigurasi benar. Proyek yang sama, dengan `node_modules` yang
  sama, berhasil di-build (`built in 751ms`, PWA `precache 21 entries`) setelah
  disalin ke path ASCII (`C:\temp\ihm-build-test`).
- Bukan karena plugin PWA, bukan karena alias `@`, bukan karena Pinia. Varian
  konfigurasi paling minimal pun gagal di path non-ASCII dan berhasil di path
  ASCII.
- `vite dev`, `vitest`, dan `vue-tsc` tetap berjalan normal di path ini.

## Cara membangun

Pilih salah satu:

1. Pindahkan repositori ke path tanpa karakter non-ASCII, misalnya
   `C:\projek\ibadah-mentoring`. Ini yang paling aman dan direkomendasikan.
2. Salin folder `frontend` ke path ASCII lalu jalankan build di sana:

   ```powershell
   $dst = "C:\temp\ihm-build"
   Copy-Item -Recurse frontend $dst
   cmd /c mklink /J "$dst\node_modules" "$PWD\frontend\node_modules"
   Set-Location $dst
   npm run build
   ```

CI di GitHub Actions berjalan di `ubuntu-latest` dengan path ASCII, jadi
langkah build di `.github/workflows/ci.yml` tidak terpengaruh.
