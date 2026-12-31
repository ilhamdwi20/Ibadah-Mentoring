## Ringkasan

<!-- Apa yang berubah dan mengapa. -->

## Fase dan acuan

- Fase: <!-- 1-5 -->
- Requirement PRD: <!-- mis. FR-AUTH-02, BR-14, SEC-04 -->

## Perubahan

- [ ] Migrasi database (dengan rollback)
- [ ] Aturan bisnis di lapisan service
- [ ] Endpoint /api/v1 sesuai kontrak Bab 9
- [ ] Unit test untuk aturan bisnis dan otorisasi
- [ ] Dokumentasi (PRD, data-model, OpenAPI) bila perlu

## Cara menguji

```bash
# backend
cd backend && composer install && php spark migrate && vendor/bin/phpunit

# frontend
cd frontend && npm ci && npm run typecheck && npm run test
```

## Daftar periksa keamanan

- [ ] Tidak ada secret, `.env`, kunci VAPID, atau data peserta asli di commit ini
- [ ] Daftar putih field; `role`, `recorded_by`, `is_flagged`, `group` tidak diterima dari peserta
- [ ] Otorisasi per objek dari identitas token; akses di luar cakupan 404
- [ ] Query berparameter dan filter memakai daftar putih
- [ ] Log tanpa password, token, alasan sakit, atau data halangan
