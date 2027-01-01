<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Fase 1 - skema yaumiyah, laporan, dan operasional (PRD Bab 8).
 *
 * Tables: yaumiyah_targets, yaumiyah_daily_logs, tilawah_entries,
 * halangan_periods, report_snapshots, push_subscriptions (P1),
 * data_requests (P1), announcements (P2).
 */
class CreateYaumiyahAndReportTables extends Migration
{
    private const CHARSET = 'utf8mb4';
    private const COLLATE = 'utf8mb4_unicode_ci';
    private const ENGINE  = 'InnoDB';

    public function up(): void
    {
        $this->createYaumiyahTargets();
        $this->createYaumiyahDailyLogs();
        $this->createTilawahEntries();
        $this->createHalanganPeriods();
        $this->createReportSnapshots();
        $this->createPushSubscriptions();
        $this->createDataRequests();
        $this->createAnnouncements();
    }

    public function down(): void
    {
        foreach ([
            'announcements',
            'data_requests',
            'push_subscriptions',
            'report_snapshots',
            'halangan_periods',
            'tilawah_entries',
            'yaumiyah_daily_logs',
            'yaumiyah_targets',
        ] as $table) {
            $this->forge->dropTable($table, true);
        }
    }

    private function options(): string
    {
        return sprintf('ENGINE=%s DEFAULT CHARSET=%s COLLATE=%s', self::ENGINE, self::CHARSET, self::COLLATE);
    }

    private function createYaumiyahTargets(): void
    {
        // BR-05/BR-16: targets are versioned per cycle start.
        $this->db->query('CREATE TABLE `yaumiyah_targets` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `component` ENUM(\'jamaah\',\'qiyam\',\'dhuha\',\'rawatib\',\'matsurat_am\',\'matsurat_pm\',\'fasting\',\'tilawah\') NOT NULL,
            `value` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `effective_cycle_start` DATE NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `yaumiyah_targets_user_component_effective_unique` (`user_id`, `component`, `effective_cycle_start`),
            CONSTRAINT `yaumiyah_targets_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createYaumiyahDailyLogs(): void
    {
        // FR-YMY-09: per-column save with row_version; components may be NULL (BR-21).
        $this->db->query('CREATE TABLE `yaumiyah_daily_logs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `log_date` DATE NOT NULL,
            `group_id_snapshot` INT UNSIGNED NOT NULL,
            `jamaah` TINYINT UNSIGNED NULL DEFAULT NULL,
            `qiyam` TINYINT UNSIGNED NULL DEFAULT NULL,
            `dhuha` TINYINT UNSIGNED NULL DEFAULT NULL,
            `rawatib` TINYINT UNSIGNED NULL DEFAULT NULL,
            `matsurat_am` TINYINT(1) NULL DEFAULT NULL,
            `matsurat_pm` TINYINT(1) NULL DEFAULT NULL,
            `fasting` TINYINT(1) NULL DEFAULT NULL,
            `row_version` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `yaumiyah_daily_logs_user_date_unique` (`user_id`, `log_date`),
            KEY `yaumiyah_daily_logs_group_date_index` (`group_id_snapshot`, `log_date`),
            CONSTRAINT `yaumiyah_daily_logs_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `yaumiyah_daily_logs_group_fk` FOREIGN KEY (`group_id_snapshot`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createTilawahEntries(): void
    {
        // FR-YMY-09: idempotency_key makes retries safe; deleted_at is a soft delete.
        $this->db->query('CREATE TABLE `tilawah_entries` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `log_date` DATE NOT NULL,
            `group_id_snapshot` INT UNSIGNED NOT NULL,
            `pages` SMALLINT UNSIGNED NOT NULL,
            `source` VARCHAR(32) NOT NULL DEFAULT \'mushaf\',
            `idempotency_key` VARCHAR(64) NOT NULL,
            `deleted_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `tilawah_entries_user_idempotency_unique` (`user_id`, `idempotency_key`),
            KEY `tilawah_entries_user_date_index` (`user_id`, `log_date`),
            CONSTRAINT `tilawah_entries_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `tilawah_entries_group_fk` FOREIGN KEY (`group_id_snapshot`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createHalanganPeriods(): void
    {
        // BR-04/BR-20: periods must not overlap; end_date may be NULL (still running).
        $this->db->query('CREATE TABLE `halangan_periods` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `start_date` DATE NOT NULL,
            `end_date` DATE NULL DEFAULT NULL,
            `deleted_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `halangan_periods_user_start_index` (`user_id`, `start_date`),
            CONSTRAINT `halangan_periods_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createReportSnapshots(): void
    {
        // BR-18: a Final period is frozen as a snapshot; corrections add a new version.
        $this->db->query('CREATE TABLE `report_snapshots` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `group_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NULL DEFAULT NULL,
            `period_type` ENUM(\'cycle\',\'monthly\',\'yearly\') NOT NULL,
            `period_start` DATE NOT NULL,
            `period_end` DATE NOT NULL,
            `version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            `payload` JSON NOT NULL,
            `finalized_at` DATETIME NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `report_snapshots_scope_unique` (`group_id`, `user_id`, `period_type`, `period_start`, `version`),
            KEY `report_snapshots_group_period_index` (`group_id`, `period_type`, `period_start`),
            CONSTRAINT `report_snapshots_group_fk` FOREIGN KEY (`group_id`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `report_snapshots_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createPushSubscriptions(): void
    {
        // P1 - FR-PRY-06/08.
        $this->db->query('CREATE TABLE `push_subscriptions` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `endpoint` VARCHAR(512) NOT NULL,
            `user_id` INT UNSIGNED NULL DEFAULT NULL,
            `city_id` INT UNSIGNED NULL DEFAULT NULL,
            `keys` JSON NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `push_subscriptions_endpoint_unique` (`endpoint`(191)),
            KEY `push_subscriptions_city_index` (`city_id`),
            KEY `push_subscriptions_user_index` (`user_id`),
            CONSTRAINT `push_subscriptions_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `push_subscriptions_city_fk` FOREIGN KEY (`city_id`)
                REFERENCES `cities` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createDataRequests(): void
    {
        // P1 - FR-PRV-02.
        $this->db->query('CREATE TABLE `data_requests` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `type` ENUM(\'access\',\'correction\',\'withdrawal\',\'deletion\') NOT NULL,
            `status` ENUM(\'open\',\'in_progress\',\'resolved\',\'rejected\') NOT NULL DEFAULT \'open\',
            `body` TEXT NULL DEFAULT NULL,
            `resolution_note` TEXT NULL DEFAULT NULL,
            `resolved_by` INT UNSIGNED NULL DEFAULT NULL,
            `resolved_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `data_requests_status_index` (`status`),
            KEY `data_requests_user_index` (`user_id`),
            CONSTRAINT `data_requests_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `data_requests_resolver_fk` FOREIGN KEY (`resolved_by`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createAnnouncements(): void
    {
        // P2 - FR-RPT-05.
        $this->db->query('CREATE TABLE `announcements` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `group_id` INT UNSIGNED NULL DEFAULT NULL,
            `created_by` INT UNSIGNED NULL DEFAULT NULL,
            `body` MEDIUMTEXT NOT NULL,
            `starts_at` DATETIME NOT NULL,
            `ends_at` DATETIME NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `announcements_group_ends_index` (`group_id`, `ends_at`),
            CONSTRAINT `announcements_group_fk` FOREIGN KEY (`group_id`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `announcements_author_fk` FOREIGN KEY (`created_by`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }
}
