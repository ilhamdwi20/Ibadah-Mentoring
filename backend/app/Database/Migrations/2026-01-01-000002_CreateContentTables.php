<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Fase 1 - konten ibadah dan data referensi (PRD Bab 8).
 *
 * Tables: cities, prayer_schedules_cache, prayer_preferences, quran_surahs,
 * quran_ayahs, dhikr_items, content_versions, user_bookmarks.
 *
 * The content itself is imported to the server; the app never hotlinks a
 * provider at runtime (README, AGENT_PROMPT aturan 7).
 */
class CreateContentTables extends Migration
{
    private const CHARSET = 'utf8mb4';
    private const COLLATE = 'utf8mb4_unicode_ci';
    private const ENGINE  = 'InnoDB';

    public function up(): void
    {
        $this->createCities();
        $this->createPrayerSchedulesCache();
        $this->createPrayerPreferences();
        $this->createQuranSurahs();
        $this->createQuranAyahs();
        $this->createDhikrItems();
        $this->createContentVersions();
        $this->createUserBookmarks();
    }

    public function down(): void
    {
        foreach ([
            'user_bookmarks',
            'content_versions',
            'dhikr_items',
            'quran_ayahs',
            'quran_surahs',
            'prayer_preferences',
            'prayer_schedules_cache',
            'cities',
        ] as $table) {
            $this->forge->dropTable($table, true);
        }
    }

    private function options(): string
    {
        return sprintf('ENGINE=%s DEFAULT CHARSET=%s COLLATE=%s', self::ENGINE, self::CHARSET, self::COLLATE);
    }

    private function createCities(): void
    {
        $this->db->query('CREATE TABLE `cities` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `code` VARCHAR(20) NOT NULL,
            `province` VARCHAR(100) NOT NULL,
            `name` VARCHAR(150) NOT NULL,
            `timezone` VARCHAR(64) NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `cities_code_unique` (`code`),
            KEY `cities_province_index` (`province`)
        ) ' . $this->options());
    }

    private function createPrayerSchedulesCache(): void
    {
        $this->db->query('CREATE TABLE `prayer_schedules_cache` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `city_id` INT UNSIGNED NOT NULL,
            `date` DATE NOT NULL,
            `imsak` VARCHAR(8) NULL DEFAULT NULL,
            `fajr` VARCHAR(8) NULL DEFAULT NULL,
            `sunrise` VARCHAR(8) NULL DEFAULT NULL,
            `dhuhr` VARCHAR(8) NULL DEFAULT NULL,
            `asr` VARCHAR(8) NULL DEFAULT NULL,
            `maghrib` VARCHAR(8) NULL DEFAULT NULL,
            `isha` VARCHAR(8) NULL DEFAULT NULL,
            `source` VARCHAR(64) NOT NULL DEFAULT \'\',
            `fetched_at` DATETIME NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `prayer_schedules_city_date_unique` (`city_id`, `date`),
            CONSTRAINT `prayer_schedules_city_fk` FOREIGN KEY (`city_id`)
                REFERENCES `cities` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createPrayerPreferences(): void
    {
        $this->db->query('CREATE TABLE `prayer_preferences` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `city_id` INT UNSIGNED NOT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `prayer_preferences_user_unique` (`user_id`),
            KEY `prayer_preferences_city_index` (`city_id`),
            CONSTRAINT `prayer_preferences_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `prayer_preferences_city_fk` FOREIGN KEY (`city_id`)
                REFERENCES `cities` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createQuranSurahs(): void
    {
        $this->db->query('CREATE TABLE `quran_surahs` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `nomor` SMALLINT UNSIGNED NOT NULL,
            `name` VARCHAR(100) NOT NULL,
            `arabic_name` VARCHAR(100) NULL DEFAULT NULL,
            `translation` VARCHAR(200) NULL DEFAULT NULL,
            `ayah_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `revelation` VARCHAR(32) NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `quran_surahs_nomor_unique` (`nomor`)
        ) ' . $this->options());
    }

    private function createQuranAyahs(): void
    {
        // P1 columns (tajwid, latin, tafsir, audio) are nullable and empty for now.
        $this->db->query('CREATE TABLE `quran_ayahs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `surah_id` INT UNSIGNED NOT NULL,
            `surah` SMALLINT UNSIGNED NOT NULL,
            `ayah` SMALLINT UNSIGNED NOT NULL,
            `text_arabic` MEDIUMTEXT NOT NULL,
            `text_translation` MEDIUMTEXT NOT NULL,
            `juz` TINYINT UNSIGNED NULL DEFAULT NULL,
            `page` SMALLINT UNSIGNED NULL DEFAULT NULL,
            `tajwid` MEDIUMTEXT NULL DEFAULT NULL,
            `latin` MEDIUMTEXT NULL DEFAULT NULL,
            `tafsir` MEDIUMTEXT NULL DEFAULT NULL,
            `audio_url` VARCHAR(255) NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `quran_ayahs_surah_ayah_unique` (`surah`, `ayah`),
            KEY `quran_ayahs_juz_index` (`juz`),
            KEY `quran_ayahs_surah_id_index` (`surah_id`),
            CONSTRAINT `quran_ayahs_surah_fk` FOREIGN KEY (`surah_id`)
                REFERENCES `quran_surahs` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }

    private function createDhikrItems(): void
    {
        $this->db->query('CREATE TABLE `dhikr_items` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `type` ENUM(\'doa\',\'matsurat\',\'tasbih\') NOT NULL,
            `variant` VARCHAR(64) NULL DEFAULT NULL,
            `session` VARCHAR(32) NULL DEFAULT NULL,
            `order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `title` VARCHAR(200) NULL DEFAULT NULL,
            `text_arabic` MEDIUMTEXT NULL DEFAULT NULL,
            `text_translation` MEDIUMTEXT NULL DEFAULT NULL,
            `hadith_source` VARCHAR(255) NULL DEFAULT NULL,
            `verified_by` VARCHAR(150) NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `dhikr_items_type_variant_order_index` (`type`, `variant`, `session`, `order`)
        ) ' . $this->options());
    }

    private function createContentVersions(): void
    {
        $this->db->query('CREATE TABLE `content_versions` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `dataset` VARCHAR(64) NOT NULL,
            `version` VARCHAR(64) NOT NULL,
            `checksum` CHAR(64) NOT NULL,
            `license_ref` VARCHAR(255) NULL DEFAULT NULL,
            `tashih_ref` VARCHAR(255) NULL DEFAULT NULL,
            `source` VARCHAR(64) NULL DEFAULT NULL,
            `verified_by` VARCHAR(150) NULL DEFAULT NULL,
            `verified_at` DATETIME NULL DEFAULT NULL,
            `published_at` DATETIME NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `content_versions_dataset_unique` (`dataset`)
        ) ' . $this->options());
    }

    private function createUserBookmarks(): void
    {
        // type = 'bookmark' (many) or 'last_read' (at most one per user).
        $this->db->query('CREATE TABLE `user_bookmarks` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL,
            `ayah_id` BIGINT UNSIGNED NULL DEFAULT NULL,
            `type` ENUM(\'bookmark\',\'last_read\') NOT NULL DEFAULT \'bookmark\',
            `surah` SMALLINT UNSIGNED NULL DEFAULT NULL,
            `ayah` SMALLINT UNSIGNED NULL DEFAULT NULL,
            `note` VARCHAR(255) NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `user_bookmarks_user_ayah_type_unique` (`user_id`, `ayah_id`, `type`),
            KEY `user_bookmarks_user_index` (`user_id`),
            KEY `user_bookmarks_ayah_index` (`ayah_id`),
            CONSTRAINT `user_bookmarks_user_fk` FOREIGN KEY (`user_id`)
                REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT `user_bookmarks_ayah_fk` FOREIGN KEY (`ayah_id`)
                REFERENCES `quran_ayahs` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ' . $this->options());
    }
}
