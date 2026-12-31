<?php

namespace App\Libraries;

use DateTimeImmutable;
use DateTimeZone;

/**
 * BR-01 Waktu.
 *
 * The database stores UTC. "Today" for yaumiyah, sessions and reports is the
 * date in the group's timezone (Asia/Jakarta, Asia/Makassar, Asia/Jayapura).
 * A user's prayer-schedule city never influences this.
 */
final class TimeService
{
    public const STORAGE_FORMAT = 'Y-m-d H:i:s';

    /**
     * Current UTC moment. Overridable in tests.
     */
    private static ?DateTimeImmutable $now = null;

    public static function now(): DateTimeImmutable
    {
        return self::$now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Freeze the clock (tests only).
     */
    public static function freeze(?string $utcDateTime = null): void
    {
        self::$now = $utcDateTime === null
            ? new DateTimeImmutable('now', new DateTimeZone('UTC'))
            : new DateTimeImmutable($utcDateTime, new DateTimeZone('UTC'));
    }

    public static function unfreeze(): void
    {
        self::$now = null;
    }

    /**
     * Format a moment for a DATETIME column (always UTC).
     */
    public static function toStorage(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format(self::STORAGE_FORMAT);
    }

    /**
     * Parse a DATETIME value read from the database as UTC.
     */
    public static function fromStorage(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /**
     * "Today" as Y-m-d in the given timezone (BR-01).
     */
    public static function today(string $timezone): string
    {
        return self::now()->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
    }

    /**
     * Convert a UTC moment to a local date string in the given timezone.
     */
    public static function localDate(DateTimeImmutable $moment, string $timezone): string
    {
        return $moment->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
    }

    /**
     * Add days to a Y-m-d date string without touching time of day.
     */
    public static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date, new DateTimeZone('UTC')))
            ->modify(sprintf('%+d days', $days))
            ->format('Y-m-d');
    }

    /**
     * Whole days between two Y-m-d dates (b - a).
     */
    public static function diffDays(string $from, string $to): int
    {
        $a = new DateTimeImmutable($from, new DateTimeZone('UTC'));
        $b = new DateTimeImmutable($to, new DateTimeZone('UTC'));

        return (int) $a->diff($b)->format('%r%a');
    }

    /**
     * True when the timezone is one of the three allowed group timezones.
     */
    public static function isAllowedTimezone(string $timezone): bool
    {
        return in_array($timezone, config('Auth')->groupTimezones, true);
    }
}
