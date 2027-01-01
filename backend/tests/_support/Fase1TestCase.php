<?php

namespace Tests\Support;

use App\Database\Migrations\CreateContentTables;
use App\Database\Migrations\CreateCoreTables;
use App\Database\Migrations\CreateMentoringTables;
use App\Database\Migrations\CreateYaumiyahAndReportTables;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Base class for Fase 1 tests.
 *
 * The tests run against the SQLite in-memory group declared in Config\Database
 * ($tests), so they need no database server and stay hermetic. Our migrations
 * use MySQL-specific DDL (ENUM, ENGINE, ...), so the schema is created here
 * with portable DDL that mirrors the same columns.
 *
 * The MySQL 8 DDL itself is verified separately with `php spark migrate` on a
 * real server (see .github/workflows/ci.yml).
 */
abstract class Fase1TestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $refresh     = false;
    protected $namespace   = null;
    protected $seed        = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
        $this->truncateAll();
        \App\Libraries\TimeService::unfreeze();
    }

    protected function tearDown(): void
    {
        \App\Libraries\TimeService::unfreeze();

        parent::tearDown();
    }

    /**
     * Portable mirror of the Fase 1 schema for SQLite.
     */
    private function createSchema(): void
    {
        $db = db_connect();

        $statements = [
            'CREATE TABLE IF NOT EXISTS groups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                timezone TEXT NOT NULL DEFAULT "Asia/Jakarta",
                mentoring_weekday INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT "user",
                gender TEXT NULL,
                password_hash TEXT NOT NULL,
                must_change_password INTEGER NOT NULL DEFAULT 1,
                temp_password_expires_at TEXT NULL,
                pending_group_id INTEGER NULL,
                planned_join_date TEXT NULL,
                deactivated_at TEXT NULL,
                anonymized_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS group_memberships (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                group_id INTEGER NOT NULL,
                joined_date TEXT NOT NULL,
                left_date TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS group_mentors (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (group_id, user_id)
            )',
            'CREATE TABLE IF NOT EXISTS app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                key TEXT NOT NULL,
                value TEXT NULL,
                effective_from TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (key, effective_from)
            )',
            'CREATE TABLE IF NOT EXISTS auth_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                client TEXT NOT NULL DEFAULT "web",
                last_used_at TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                revoked_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS consents (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                type TEXT NOT NULL,
                version TEXT NOT NULL DEFAULT "",
                granted_at TEXT NOT NULL,
                revoked_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS privacy_notices (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                version TEXT NOT NULL UNIQUE,
                body TEXT NOT NULL,
                is_material INTEGER NOT NULL DEFAULT 0,
                published_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                actor_id INTEGER NULL,
                action TEXT NOT NULL,
                object_type TEXT NULL,
                object_id TEXT NULL,
                metadata TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS login_attempts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL,
                ip TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',            'CREATE TABLE IF NOT EXISTS content_versions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                dataset TEXT NOT NULL UNIQUE,
                version TEXT NOT NULL,
                checksum TEXT NOT NULL,
                license_ref TEXT NULL,
                tashih_ref TEXT NULL,
                source TEXT NULL,
                verified_by TEXT NULL,
                verified_at TEXT NULL,
                published_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            // --- Fase 4: konten ibadah --------------------------------------
            'CREATE TABLE IF NOT EXISTS cities (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT NOT NULL UNIQUE,
                province TEXT NOT NULL,
                name TEXT NOT NULL,
                timezone TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS prayer_schedules_cache (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                city_id INTEGER NOT NULL,
                date TEXT NOT NULL,
                imsak TEXT NULL,
                fajr TEXT NULL,
                sunrise TEXT NULL,
                dhuhr TEXT NULL,
                asr TEXT NULL,
                maghrib TEXT NULL,
                isha TEXT NULL,
                source TEXT NOT NULL DEFAULT "",
                fetched_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (city_id, date)
            )',
            'CREATE TABLE IF NOT EXISTS prayer_preferences (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL UNIQUE,
                city_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS quran_surahs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nomor INTEGER NOT NULL UNIQUE,
                name TEXT NOT NULL,
                arabic_name TEXT NULL,
                translation TEXT NULL,
                ayah_count INTEGER NOT NULL DEFAULT 0,
                revelation TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS quran_ayahs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                surah_id INTEGER NOT NULL,
                surah INTEGER NOT NULL,
                ayah INTEGER NOT NULL,
                text_arabic TEXT NOT NULL,
                text_translation TEXT NOT NULL,
                juz INTEGER NULL,
                page INTEGER NULL,
                tajwid TEXT NULL,
                latin TEXT NULL,
                tafsir TEXT NULL,
                audio_url TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (surah, ayah)
            )',
            'CREATE TABLE IF NOT EXISTS dhikr_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type TEXT NOT NULL,
                variant TEXT NULL,
                session TEXT NULL,
                "order" INTEGER NOT NULL DEFAULT 0,
                title TEXT NULL,
                text_arabic TEXT NULL,
                text_translation TEXT NULL,
                hadith_source TEXT NULL,
                verified_by TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS user_bookmarks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                ayah_id INTEGER NULL,
                type TEXT NOT NULL DEFAULT "bookmark",
                surah INTEGER NULL,
                ayah INTEGER NULL,
                note TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (user_id, ayah_id, type)
            )',
            // --- Fase 2: mentoring -------------------------------------------
            'CREATE TABLE IF NOT EXISTS cycles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id INTEGER NOT NULL,
                start_date TEXT NOT NULL,
                end_date TEXT NOT NULL,
                is_transition INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS mentoring_sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id INTEGER NOT NULL,
                cycle_id INTEGER NULL,
                title TEXT NOT NULL,
                planned_date TEXT NOT NULL,
                start_at TEXT NOT NULL,
                end_at TEXT NOT NULL,
                grace_end_at TEXT NOT NULL,
                timezone TEXT NOT NULL DEFAULT "Asia/Jakarta",
                status TEXT NOT NULL DEFAULT "scheduled",
                cancel_reason TEXT NULL,
                cancelled_at TEXT NULL,
                finalized_at TEXT NULL,
                qr_secret BLOB NOT NULL,
                speaker TEXT NULL,
                notes TEXT NULL,
                headcount INTEGER NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS mentoring_attendances (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                group_id_snapshot INTEGER NOT NULL,
                status TEXT NOT NULL,
                reason TEXT NULL,
                recorded_by INTEGER NULL,
                recorded_at TEXT NOT NULL,
                is_late INTEGER NOT NULL DEFAULT 0,
                device_hash TEXT NULL,
                is_flagged INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (session_id, user_id)
            )',
            'CREATE TABLE IF NOT EXISTS mentoring_attendance_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                attendance_id INTEGER NOT NULL,
                actor_id INTEGER NULL,
                old_status TEXT NULL,
                new_status TEXT NULL,
                note TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            // --- Fase 3: yaumiyah --------------------------------------------
            'CREATE TABLE IF NOT EXISTS yaumiyah_targets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                component TEXT NOT NULL,
                value INTEGER NOT NULL DEFAULT 0,
                effective_cycle_start TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (user_id, component, effective_cycle_start)
            )',
            'CREATE TABLE IF NOT EXISTS yaumiyah_daily_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                log_date TEXT NOT NULL,
                group_id_snapshot INTEGER NOT NULL,
                jamaah INTEGER NULL,
                qiyam INTEGER NULL,
                dhuha INTEGER NULL,
                rawatib INTEGER NULL,
                matsurat_am INTEGER NULL,
                matsurat_pm INTEGER NULL,
                fasting INTEGER NULL,
                row_version INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (user_id, log_date)
            )',
            'CREATE TABLE IF NOT EXISTS tilawah_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                log_date TEXT NOT NULL,
                group_id_snapshot INTEGER NOT NULL,
                pages INTEGER NOT NULL,
                source TEXT NOT NULL DEFAULT "mushaf",
                idempotency_key TEXT NOT NULL,
                deleted_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (user_id, idempotency_key)
            )',
            'CREATE TABLE IF NOT EXISTS halangan_periods (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                start_date TEXT NOT NULL,
                end_date TEXT NULL,
                deleted_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS report_snapshots (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                period_type TEXT NOT NULL,
                period_start TEXT NOT NULL,
                period_end TEXT NOT NULL,
                version INTEGER NOT NULL DEFAULT 1,
                payload TEXT NOT NULL,
                finalized_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (group_id, user_id, period_type, period_start, version)
            )',
        ];

        foreach ($statements as $sql) {
            $db->query($sql);
        }

        // SEC-11: cermin trigger MySQL yang membuat audit_logs append-only.
        // Dijalankan terpisah karena SQLite tidak mendukung IF NOT EXISTS
        // untuk trigger.
        $db->query('DROP TRIGGER IF EXISTS audit_logs_no_update');
        $db->query('DROP TRIGGER IF EXISTS audit_logs_no_delete');

        $db->query("CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
            BEGIN SELECT RAISE(ABORT, 'audit_logs bersifat append-only (SEC-11): baris tidak boleh diubah'); END");

        $db->query("CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs
            BEGIN SELECT RAISE(ABORT, 'audit_logs bersifat append-only (SEC-11): baris tidak boleh dihapus'); END");
    }

    private function truncateAll(): void
    {
        $db = db_connect();

        // Trigger append-only harus dilepas lebih dulu; kalau tidak,
        // DELETE FROM audit_logs ditolak oleh trigger itu sendiri.
        $db->query('DROP TRIGGER IF EXISTS audit_logs_no_update');
        $db->query('DROP TRIGGER IF EXISTS audit_logs_no_delete');

        foreach ([
            'audit_logs',
            'user_bookmarks',
            'dhikr_items',
            'quran_ayahs',
            'quran_surahs',
            'prayer_preferences',
            'prayer_schedules_cache',
            'cities',
            'yaumiyah_targets',
            'yaumiyah_daily_logs',
            'tilawah_entries',
            'halangan_periods',
            'mentoring_attendance_logs',
            'mentoring_attendances',
            'mentoring_sessions',
            'cycles',
            'report_snapshots',
            'login_attempts',
            'consents',
            'auth_tokens',
            'group_mentors',
            'group_memberships',
            'privacy_notices',
            'app_settings',
            'content_versions',
            'users',
            'groups',
        ] as $table) {
            $db->query('DELETE FROM ' . $table);
            $db->query('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
        }

        $db->query("CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
            BEGIN SELECT RAISE(ABORT, 'audit_logs bersifat append-only (SEC-11): baris tidak boleh diubah'); END");

        $db->query("CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs
            BEGIN SELECT RAISE(ABORT, 'audit_logs bersifat append-only (SEC-11): baris tidak boleh dihapus'); END");
    }

    /**
     * Insert a group and return its id.
     */
    protected function makeGroup(string $name = 'Kelompok A', string $timezone = 'Asia/Jakarta', int $weekday = 1): int
    {
        $now = \App\Libraries\TimeService::toStorage(\App\Libraries\TimeService::now());

        db_connect()->table('groups')->insert([
            'name'              => $name,
            'timezone'          => $timezone,
            'mentoring_weekday' => $weekday,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        return (int) db_connect()->insertID();
    }

    /**
     * Insert a user and return the row.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected function makeUser(string $username, string $role = 'user', array $overrides = []): array
    {
        $now = \App\Libraries\TimeService::toStorage(\App\Libraries\TimeService::now());

        $row = array_merge([
            'username'                 => $username,
            'name'                     => ucfirst($username),
            'role'                     => $role,
            'gender'                   => $role === 'user' ? 'L' : null,
            'password_hash'            => \App\Libraries\PasswordService::hash('password123'),
            'must_change_password'     => 0,
            'temp_password_expires_at' => null,
            'pending_group_id'         => null,
            'planned_join_date'        => null,
            'deactivated_at'           => null,
            'anonymized_at'            => null,
            'created_at'               => $now,
            'updated_at'               => $now,
        ], $overrides);

        db_connect()->table('users')->insert($row);

        $row['id'] = (int) db_connect()->insertID();

        return $row;
    }

    /**
     * Assign a mentor to a group.
     */
    protected function assignMentor(int $groupId, int $userId): void
    {
        $now = \App\Libraries\TimeService::toStorage(\App\Libraries\TimeService::now());

        db_connect()->table('group_mentors')->insert([
            'group_id'   => $groupId,
            'user_id'    => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Publish a privacy notice and return its version.
     */
    protected function publishPrivacyNotice(string $version = '1.0'): string
    {
        $now = \App\Libraries\TimeService::toStorage(\App\Libraries\TimeService::now());

        db_connect()->table('privacy_notices')->insert([
            'version'      => $version,
            'body'         => 'Pemberitahuan privasi versi ' . $version,
            'is_material'  => 0,
            'published_at' => $now,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        return $version;
    }

    /**
     * Add a membership (BR-02). left_date null = still active.
     */
    protected function addMembership(int $userId, int $groupId, string $joinedDate, ?string $leftDate = null): int
    {
        $now = \App\Libraries\TimeService::toStorage(\App\Libraries\TimeService::now());

        db_connect()->table('group_memberships')->insert([
            'user_id'     => $userId,
            'group_id'    => $groupId,
            'joined_date' => $joinedDate,
            'left_date'   => $leftDate,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        return (int) db_connect()->insertID();
    }

    /**
     * Insert a mentoring session directly, bypassing the service, so tests can
     * place a session at any point in its lifecycle.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected function makeSession(int $groupId, array $overrides = []): array
    {
        $now = \App\Libraries\TimeService::toStorage(\App\Libraries\TimeService::now());

        $start = (string) ($overrides['start_at'] ?? '2026-01-05 02:00:00');
        $end   = (string) ($overrides['end_at'] ?? '2026-01-05 04:00:00');

        $row = array_merge([
            'group_id'     => $groupId,
            'cycle_id'     => null,
            'title'        => 'Sesi Mentoring',
            'planned_date' => substr($start, 0, 10),
            'start_at'     => $start,
            'end_at'       => $end,
            'grace_end_at' => \App\Libraries\SessionPhase::graceEndFor($end),
            'timezone'     => 'Asia/Jakarta',
            'status'       => 'scheduled',
            'cancel_reason' => null,
            'cancelled_at' => null,
            'finalized_at' => null,
            'qr_secret'    => random_bytes(32),
            'speaker'      => null,
            'notes'        => null,
            'headcount'    => null,
            'created_at'   => $now,
            'updated_at'   => $now,
        ], $overrides);

        db_connect()->table('mentoring_sessions')->insert($row);

        $row['id'] = (int) db_connect()->insertID();

        return $row;
    }
}
