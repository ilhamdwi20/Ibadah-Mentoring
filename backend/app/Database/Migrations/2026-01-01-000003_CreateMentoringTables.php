<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Fase 1 - skema mentoring (PRD Bab 8). Perilaku endpoint menyusul di Fase 2.
 *
 * Tables: cycles, mentoring_sessions, mentoring_attendances,
 * mentoring_attendance_logs, attendance_attachments.
 */
class CreateMentoringTables extends Migration
{
    private const CHARSET = 'utf8mb4';
    private const COLLATE = 'utf8mb4_unicode_ci';
    private const ENGINE  = 'InnoDB';

    public function up(): void
    {
        $this->createCycles();
        $this->createMentoringSessions();
        $this->createMentoringAttendances();
        $this->createMentoringAttendanceLogs();
        $this->createAttendanceAttachments();
    }

    public function down(): void
    {
        foreach ([
            'attendance_attachments',
            'mentoring_attendance_logs',
            'mentoring_attendances',
            'mentoring_sessions',
            'cycles',
        ] as $table) {
            $this->forge->dropTable($table, true);
        }
    }

    private function options(): string
    {
        return sprintf('ENGINE=%s DEFAULT CHARSET=%s COLLATE=%s', self::ENGINE, self::CHARSET, self::COLLATE);
    }

    private function createCycles(): void
    {
        $this->db->query('CREATE TABLE `cycles` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `group_id` INT UNSIGNED NOT NULL,
            `start_date` DATE NOT NULL,
            `end_date` DATE NOT NULL,
            `is_transition` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `cycles_group_start_unique` (`group_id`, `start_date`),
            KEY `cycles_group_end_index` (`group_id`, `end_date`),
            CONSTRAINT `cycles_group_fk` FOREIGN KEY (`group_id`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createMentoringSessions(): void
    {
        // qr_secret is 32 random bytes per session and is never sent to a client (SEC-08).
        $this->db->query('CREATE TABLE `mentoring_sessions` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `group_id` INT UNSIGNED NOT NULL,
            `cycle_id` INT UNSIGNED NULL DEFAULT NULL,
            `title` VARCHAR(200) NOT NULL,
            `planned_date` DATE NOT NULL,
            `start_at` DATETIME NOT NULL,
            `end_at` DATETIME NOT NULL,
            `grace_end_at` DATETIME NOT NULL,
            `timezone` VARCHAR(64) NOT NULL DEFAULT \'Asia/Jakarta\',
            `status` ENUM(\'scheduled\',\'open\',\'closed\',\'cancelled\') NOT NULL DEFAULT \'scheduled\',
            `cancel_reason` VARCHAR(255) NULL DEFAULT NULL,
            `cancelled_at` DATETIME NULL DEFAULT NULL,
            `finalized_at` DATETIME NULL DEFAULT NULL,
            `qr_secret` VARBINARY(64) NOT NULL,
            `speaker` VARCHAR(150) NULL DEFAULT NULL,
            `notes` MEDIUMTEXT NULL DEFAULT NULL,
            `headcount` SMALLINT UNSIGNED NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `mentoring_sessions_status_grace_index` (`status`, `grace_end_at`),
            KEY `mentoring_sessions_group_start_index` (`group_id`, `start_at`),
            KEY `mentoring_sessions_cycle_index` (`cycle_id`),
            CONSTRAINT `mentoring_sessions_group_fk` FOREIGN KEY (`group_id`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `mentoring_sessions_cycle_fk` FOREIGN KEY (`cycle_id`)
                REFERENCES `cycles` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createMentoringAttendances(): void
    {
        $this->db->query('CREATE TABLE `mentoring_attendances` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `session_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL,
            `group_id_snapshot` INT UNSIGNED NOT NULL,
            `status` ENUM(\'hadir\',\'izin\',\'sakit\',\'alpa\') NOT NULL,
            `reason` VARCHAR(255) NULL DEFAULT NULL,
            `recorded_by` INT UNSIGNED NULL DEFAULT NULL,
            `recorded_at` DATETIME NOT NULL,
            `is_late` TINYINT(1) NOT NULL DEFAULT 0,
            `device_hash` CHAR(64) NULL DEFAULT NULL,
            `is_flagged` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `mentoring_attendances_session_user_unique` (`session_id`, `user_id`),
            KEY `mentoring_attendances_user_session_index` (`user_id`, `session_id`),
            KEY `mentoring_attendances_group_snapshot_index` (`group_id_snapshot`),
            CONSTRAINT `mentoring_attendances_session_fk` FOREIGN KEY (`session_id`)
                REFERENCES `mentoring_sessions` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `mentoring_attendances_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `mentoring_attendances_group_fk` FOREIGN KEY (`group_id_snapshot`)
                REFERENCES `groups` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createMentoringAttendanceLogs(): void
    {
        $this->db->query('CREATE TABLE `mentoring_attendance_logs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `attendance_id` INT UNSIGNED NOT NULL,
            `actor_id` INT UNSIGNED NULL DEFAULT NULL,
            `old_status` VARCHAR(16) NULL DEFAULT NULL,
            `new_status` VARCHAR(16) NULL DEFAULT NULL,
            `note` VARCHAR(255) NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `mentoring_attendance_logs_attendance_index` (`attendance_id`),
            CONSTRAINT `mentoring_attendance_logs_attendance_fk` FOREIGN KEY (`attendance_id`)
                REFERENCES `mentoring_attendances` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `mentoring_attendance_logs_actor_fk` FOREIGN KEY (`actor_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createAttendanceAttachments(): void
    {
        // P2 - schema exists so Fase 2 can add the endpoint without a new migration.
        $this->db->query('CREATE TABLE `attendance_attachments` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `attendance_id` INT UNSIGNED NOT NULL,
            `storage_key` VARCHAR(255) NOT NULL,
            `mime` VARCHAR(100) NOT NULL,
            `size` INT UNSIGNED NOT NULL DEFAULT 0,
            `uploaded_by` INT UNSIGNED NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `attendance_attachments_attendance_index` (`attendance_id`),
            CONSTRAINT `attendance_attachments_attendance_fk` FOREIGN KEY (`attendance_id`)
                REFERENCES `mentoring_attendances` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `attendance_attachments_uploader_fk` FOREIGN KEY (`uploaded_by`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }
}
