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
}
