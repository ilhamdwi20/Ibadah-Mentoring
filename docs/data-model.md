# Model Data (Fase 1)

Acuan: `docs/PRD.md` Bab 8. Semua tabel punya `id`, `created_at`, `updated_at`.
Engine InnoDB, charset `utf8mb4`, collation `utf8mb4_unicode_ci`.
Foreign key memakai `RESTRICT`; akun dinonaktifkan atau dianonimkan, tidak dihapus keras.

## Ringkasan migrasi

| Migrasi | Tabel | Fase |
| --- | --- | --- |
| `CreateCoreTables` | users, groups, group_memberships, group_mentors, app_settings, auth_tokens, consents, audit_logs, privacy_notices, login_attempts | 1 |
| `CreateContentTables` | cities, prayer_schedules_cache, prayer_preferences, quran_surahs, quran_ayahs, dhikr_items, content_versions, user_bookmarks | 1 (konsumsi konten Fase 4) |
| `CreateMentoringTables` | cycles, mentoring_sessions, mentoring_attendances, mentoring_attendance_logs, attendance_attachments | 1 (perilaku Fase 2) |
| `CreateYaumiyahAndReportTables` | yaumiyah_targets, yaumiyah_daily_logs, tilawah_entries, halangan_periods, report_snapshots, push_subscriptions, data_requests, announcements | 1 (perilaku Fase 3) |

Total 30 tabel sesuai PRD Bab 8 (26 MVP + 4 menyusul: push_subscriptions P1, data_requests P1, announcements P2, attendance_attachments P2), ditambah satu tabel pendukung `login_attempts` untuk penghitung pembatasan login FR-AUTH-02.

## Tabel pendukung

### `login_attempts`

Tidak ada di PRD Bab 8. Dibutuhkan FR-AUTH-02: 5 kegagalan per 15 menit per akun dan 100 per IP harus dibalas 429, sehingga penghitungnya perlu disimpan.

| Kolom | Tipe | Catatan |
| --- | --- | --- |
| id | BIGINT UNSIGNED AI | |
| username | VARCHAR(64) | |
| ip | VARCHAR(45) | cukup untuk IPv6 |
| created_at, updated_at | DATETIME | UTC |

Indeks: `(username, created_at)`, `(ip, created_at)`.

## Kolom kunci per tabel

### Akun dan kelompok

| Tabel | Kolom penting | Constraint / indeks |
| --- | --- | --- |
| `users` | username, name, role (`user`/`admin`/`super_admin`), gender (`L`/`P`), password_hash, must_change_password, temp_password_expires_at, pending_group_id, planned_join_date, deactivated_at, anonymized_at | unik `username`; indeks `role`, `pending_group_id` |
| `groups` | name, timezone, mentoring_weekday | unik `name` |
| `group_memberships` | user_id, group_id, joined_date, left_date | indeks `(group_id, joined_date, left_date)`; tumpang tindih dicek di service (BR-02) |
| `group_mentors` | group_id, user_id | unik `(group_id, user_id)`; indeks `user_id` |
| `app_settings` | key, value, effective_from | unik `(key, effective_from)` |
| `auth_tokens` | user_id, token_hash, client (`web`/`mobile`), last_used_at, expires_at, revoked_at | unik `token_hash`; indeks `user_id`, `expires_at` |
| `consents` | user_id, type (`privacy`/`halangan`/`exact_percentage`), version, granted_at, revoked_at | indeks `(user_id, type)` |
| `privacy_notices` | version, body, is_material, published_at | unik `version` |
| `audit_logs` | actor_id, action, object_type, object_id, metadata | append-only (SEC-11); indeks `(object_type, object_id)`, `actor_id`, `action` |

### Konten ibadah

| Tabel | Kolom penting | Constraint / indeks |
| --- | --- | --- |
| `cities` | code, province, name, timezone | unik `code`; indeks `province` |
| `prayer_schedules_cache` | city_id, date, imsak…isha, source, fetched_at | unik `(city_id, date)` |
| `prayer_preferences` | user_id, city_id | unik `user_id` |
| `quran_surahs` | nomor, name, ayah_count | unik `nomor` |
| `quran_ayahs` | surah_id, surah, ayah, text_arabic, text_translation, juz, page, tajwid, latin, tafsir, audio_url | unik `(surah, ayah)`; indeks `juz` |
| `dhikr_items` | type (`doa`/`matsurat`/`tasbih`), variant, session, order, text_arabic, hadith_source, verified_by | indeks `(type, variant, session, order)` |
| `content_versions` | dataset, version, checksum, license_ref, tashih_ref, source, verified_by, verified_at, published_at | unik `dataset` |
| `user_bookmarks` | user_id, ayah_id, type (`bookmark`/`last_read`), surah, ayah | unik `(user_id, ayah_id, type)` |

### Mentoring

| Tabel | Kolom penting | Constraint / indeks |
| --- | --- | --- |
| `cycles` | group_id, start_date, end_date, is_transition | unik `(group_id, start_date)`; indeks `(group_id, end_date)` |
| `mentoring_sessions` | group_id, cycle_id, title, planned_date, start_at, end_at, grace_end_at, timezone, status, cancel_reason, cancelled_at, finalized_at, qr_secret, speaker, notes, headcount | indeks `(status, grace_end_at)`, `(group_id, start_at)` |
| `mentoring_attendances` | session_id, user_id, group_id_snapshot, status, reason, recorded_by, recorded_at, is_late, device_hash, is_flagged | unik `(session_id, user_id)`; indeks `(user_id, session_id)` |
| `mentoring_attendance_logs` | attendance_id, actor_id, old_status, new_status, note | indeks `attendance_id` |
| `attendance_attachments` | attendance_id, storage_key, mime, size, uploaded_by | P2 |

### Yaumiyah, laporan, operasional

| Tabel | Kolom penting | Constraint / indeks |
| --- | --- | --- |
| `yaumiyah_targets` | user_id, component, value, effective_cycle_start | unik `(user_id, component, effective_cycle_start)` |
| `yaumiyah_daily_logs` | user_id, log_date, group_id_snapshot, jamaah, qiyam, dhuha, rawatib, matsurat_am, matsurat_pm, fasting, row_version | unik `(user_id, log_date)`; indeks `(group_id_snapshot, log_date)` |
| `tilawah_entries` | user_id, log_date, group_id_snapshot, pages, source, idempotency_key, deleted_at | unik `(user_id, idempotency_key)`; indeks `(user_id, log_date)` |
| `halangan_periods` | user_id, start_date, end_date, deleted_at | indeks `(user_id, start_date)`; tanpa tumpang tindih (dicek di service) |
| `report_snapshots` | group_id, user_id, period_type, period_start, period_end, version, payload, finalized_at | unik `(group_id, user_id, period_type, period_start, version)` |
| `push_subscriptions` | endpoint, user_id, city_id, keys | unik `endpoint(191)`; P1 |
| `data_requests` | user_id, type, status, resolved_by, resolved_at | indeks `status`; P1 |
| `announcements` | group_id, created_by, body, starts_at, ends_at | indeks `(group_id, ends_at)`; P2 |

## Catatan implementasi

- **`qr_secret`** disimpan `VARBINARY(64)` (32 byte acak per sesi) dan tidak pernah dikirim ke klien (SEC-08).
- **Nilai UTC**: semua `DATETIME` disimpan UTC; "hari ini" mengikuti `groups.timezone` (BR-01).
- **Komponen yaumiyah** boleh `NULL`, bukan 0 (BR-21). `halangan_periods.end_date` boleh `NULL` (periode berjalan).
- **`row_version`** pada `yaumiyah_daily_logs` dipakai untuk `PATCH` optimistis; konflik dibalas 409 (FR-YMY-09).
- **`idempotency_key`** pada `tilawah_entries` membuat ulang permintaan aman (FR-YMY-09).
- **`audit_logs`** append-only (SEC-11): tidak ada rute ubah atau hapus, dan ketiga migrasi memasang trigger MySQL
  `audit_logs_no_update` / `audit_logs_no_delete` yang menolak `UPDATE` dan `DELETE` dengan `SQLSTATE 45000`.
  Test SQLite memasang trigger yang sama sebagai cermin.
- **`login_attempts.username`** disimpan dalam bentuk huruf kecil (`AuthService::normaliseUsername`).
  Tanpa itu, `budi` / `Budi` / `BUDI` akan menjadi penghitung terpisah dan pembatasan FR-AUTH-02 bisa dilewati.
