<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Fase 1 - inti akun, kelompok, persetujuan, pengaturan, audit.
 *
 * Tables: users, groups, group_memberships, group_mentors, app_settings,
 * auth_tokens, consents, audit_logs, privacy_notices, login_attempts.
 *
 * Conventions (PRD Bab 8):
 *  - every table has id, created_at, updated_at;
 *  - foreign keys use RESTRICT (accounts are deactivated, never hard-deleted);
 *  - engine InnoDB, charset utf8mb4, collation utf8mb4_unicode_ci.
 *
 * login_attempts is a support table (not in PRD Bab 8): FR-AUTH-02 requires
 * 5 failures per 15 minutes per account and 100 per IP to answer 429, and the
 * counter must survive across requests, so it needs persistence.
 */
class CreateCoreTables extends Migration
{
    private const CHARSET  = 'utf8mb4';
    private const COLLATE  = 'utf8mb4_unicode_ci';
    private const ENGINE   = 'InnoDB';

    public function up(): void
    {
        $this->createGroups();
        $this->createUsers();
        $this->createGroupMemberships();
        $this->createGroupMentors();
        $this->createAppSettings();
        $this->createAuthTokens();
        $this->createConsents();
        $this->createAuditLogs();
        $this->createPrivacyNotices();
        $this->createLoginAttempts();
    }

    public function down(): void
    {
        foreach ([
            'login_attempts',
            'privacy_notices',
            'audit_logs',
            'consents',
            'auth_tokens',
            'app_settings',
            'group_mentors',
            'group_memberships',
            'groups',
            'users',
        ] as $table) {
            $this->forge->dropTable($table, true);
        }
    }

    private function options(): string
    {
        return sprintf('ENGINE=%s DEFAULT CHARSET=%s COLLATE=%s', self::ENGINE, self::CHARSET, self::COLLATE);
    }

    private function createUsers(): void
    {
        $this->db->query('CREATE TABLE `users` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `username` VARCHAR(64) NOT NULL,
            `name` VARCHAR(150) NOT NULL,
            `role` ENUM(\'user\',\'admin\',\'super_admin\') NOT NULL DEFAULT \'user\',
            `gender` ENUM(\'L\',\'P\') NULL DEFAULT NULL,
            `password_hash` VARCHAR(255) NOT NULL,
            `must_change_password` TINYINT(1) NOT NULL DEFAULT 1,
            `temp_password_expires_at` DATETIME NULL DEFAULT NULL,
            `pending_group_id` INT UNSIGNED NULL DEFAULT NULL,
            `planned_join_date` DATE NULL DEFAULT NULL,
            `deactivated_at` DATETIME NULL DEFAULT NULL,
            `anonymized_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `users_username_unique` (`username`),
            KEY `users_role_index` (`role`),
            KEY `users_pending_group_index` (`pending_group_id`),
            CONSTRAINT `users_pending_group_fk` FOREIGN KEY (`pending_group_id`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createGroups(): void
    {
        $this->db->query('CREATE TABLE `groups` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(150) NOT NULL,
            `timezone` VARCHAR(64) NOT NULL DEFAULT \'Asia/Jakarta\',
            `mentoring_weekday` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `groups_name_unique` (`name`)
        ) ' . $this->options());
    }

    private function createGroupMemberships(): void
    {
        $this->db->query('CREATE TABLE `group_memberships` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `group_id` INT UNSIGNED NOT NULL,
            `joined_date` DATE NOT NULL,
            `left_date` DATE NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `group_memberships_group_window_index` (`group_id`, `joined_date`, `left_date`),
            KEY `group_memberships_user_index` (`user_id`),
            CONSTRAINT `group_memberships_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `group_memberships_group_fk` FOREIGN KEY (`group_id`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createGroupMentors(): void
    {
        $this->db->query('CREATE TABLE `group_mentors` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `group_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `group_mentors_group_user_unique` (`group_id`, `user_id`),
            KEY `group_mentors_user_index` (`user_id`),
            CONSTRAINT `group_mentors_group_fk` FOREIGN KEY (`group_id`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `group_mentors_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createAppSettings(): void
    {
        $this->db->query('CREATE TABLE `app_settings` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `key` VARCHAR(100) NOT NULL,
            `value` TEXT NULL DEFAULT NULL,
            `effective_from` DATE NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `app_settings_key_effective_unique` (`key`, `effective_from`)
        ) ' . $this->options());
    }

    private function createAuthTokens(): void
    {
        $this->db->query('CREATE TABLE `auth_tokens` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `token_hash` CHAR(64) NOT NULL,
            `client` ENUM(\'web\',\'mobile\') NOT NULL DEFAULT \'web\',
            `last_used_at` DATETIME NOT NULL,
            `expires_at` DATETIME NOT NULL,
            `revoked_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `auth_tokens_hash_unique` (`token_hash`),
            KEY `auth_tokens_user_index` (`user_id`),
            KEY `auth_tokens_expires_index` (`expires_at`),
            CONSTRAINT `auth_tokens_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createConsents(): void
    {
        $this->db->query('CREATE TABLE `consents` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `type` ENUM(\'privacy\',\'halangan\',\'exact_percentage\') NOT NULL,
            `version` VARCHAR(32) NOT NULL DEFAULT \'\',
            `granted_at` DATETIME NOT NULL,
            `revoked_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `consents_user_type_index` (`user_id`, `type`),
            CONSTRAINT `consents_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createAuditLogs(): void
    {
        // SEC-11: append-only. There is no API route that updates or deletes rows.
        $this->db->query('CREATE TABLE `audit_logs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `actor_id` INT UNSIGNED NULL DEFAULT NULL,
            `action` VARCHAR(64) NOT NULL,
            `object_type` VARCHAR(64) NULL DEFAULT NULL,
            `object_id` VARCHAR(64) NULL DEFAULT NULL,
            `metadata` JSON NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `audit_logs_object_index` (`object_type`, `object_id`),
            KEY `audit_logs_actor_index` (`actor_id`),
            KEY `audit_logs_action_index` (`action`),
            CONSTRAINT `audit_logs_actor_fk` FOREIGN KEY (`actor_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());

        // Penegakan di tingkat basis data, bukan hanya konvensi kode: baris
        // audit log tidak boleh diubah atau dihapus lewat jalur mana pun.
        $this->db->query('CREATE TRIGGER `audit_logs_no_update` BEFORE UPDATE ON `audit_logs`
            FOR EACH ROW SIGNAL SQLSTATE \'45000\'
            SET MESSAGE_TEXT = \'audit_logs bersifat append-only (SEC-11): baris tidak boleh diubah\'');

        $this->db->query('CREATE TRIGGER `audit_logs_no_delete` BEFORE DELETE ON `audit_logs`
            FOR EACH ROW SIGNAL SQLSTATE \'45000\'
            SET MESSAGE_TEXT = \'audit_logs bersifat append-only (SEC-11): baris tidak boleh dihapus\'');
    }

    private function createPrivacyNotices(): void
    {
        $this->db->query('CREATE TABLE `privacy_notices` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `version` VARCHAR(32) NOT NULL,
            `body` MEDIUMTEXT NOT NULL,
            `is_material` TINYINT(1) NOT NULL DEFAULT 0,
            `published_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `privacy_notices_version_unique` (`version`),
            KEY `privacy_notices_published_index` (`published_at`)
        ) ' . $this->options());
    }

    /**
     * Login throttling counters (FR-AUTH-02).
     *
     * ip is stored as a 45-char string to fit IPv6; it is not personal data
     * beyond what the audit log already records.
     */
    private function createLoginAttempts(): void
    {
        $this->db->query('CREATE TABLE `login_attempts` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `username` VARCHAR(64) NOT NULL,
            `ip` VARCHAR(45) NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `login_attempts_username_created_index` (`username`, `created_at`),
            KEY `login_attempts_ip_created_index` (`ip`, `created_at`)
        ) ' . $this->options());
    }
}
