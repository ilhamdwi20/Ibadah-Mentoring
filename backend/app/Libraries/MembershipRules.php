<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * Aturan keanggotaan (BR-02, BR-15).
 *
 * - Perubahan joined_date/left_date tidak boleh menambah atau mengurangi
 *   keanggotaan pada tanggal sesi closed atau tanggal dalam siklus Final.
 * - Menonaktifkan akun pada hari D menutup keanggotaan pada D-1, atau pada
 *   tanggal sesi closed terakhir bila lebih akhir.
 */
final class MembershipRules
{
    /**
     * BR-15: closing date D-1, or the latest closed-session date if later.
     */
    public static function closingLeftDate(
        BaseConnection $db,
        int $groupId,
        string $today,
        ?string $timezone = null
    ): string {
        $timezone = $timezone ?? self::groupTimezone($db, $groupId);
        $left     = TimeService::addDays($today, -1);

        foreach (self::closedSessionDates($db, $groupId, $timezone) as $date) {
            if ($date <= $today && $date > $left) {
                $left = $date;
            }
        }

        return $left;
    }

    /**
     * BR-15: opening [joinedDate, ...] is allowed only when it does not add
     * membership on a closed-session date or a date inside a Final cycle.
     */
    public static function canOpen(BaseConnection $db, int $groupId, string $joinedDate, string $today): bool
    {
        $timezone = self::groupTimezone($db, $groupId);

        foreach (self::closedSessionDates($db, $groupId, $timezone) as $date) {
            if ($date >= $joinedDate) {
                return false;
            }
        }

        return ! self::hasFinalCycleAfter($db, $groupId, $today, $joinedDate, false);
    }

    /**
     * BR-15: closing at leftDate removes membership from dates after
     * leftDate; allowed only when none of those dates is a closed session or
     * inside a Final cycle.
     */
    public static function canClose(BaseConnection $db, int $groupId, string $leftDate, string $today): bool
    {
        $timezone = self::groupTimezone($db, $groupId);

        foreach (self::closedSessionDates($db, $groupId, $timezone) as $date) {
            if ($date > $leftDate) {
                return false;
            }
        }

        return ! self::hasFinalCycleAfter($db, $groupId, $today, $leftDate, true);
    }

    /**
     * @return list<string>
     */
    public static function closedSessionDates(BaseConnection $db, int $groupId, ?string $timezone = null): array
    {
        $timezone = $timezone ?? self::groupTimezone($db, $groupId);

        $rows = $db->table('mentoring_sessions')
            ->select('start_at, planned_date, timezone')
            ->where('group_id', $groupId)
            ->where('status', 'closed')
            ->get()
            ->getResultArray();

        $dates = [];

        foreach ($rows as $row) {
            $sessionTz = (string) ($row['timezone'] ?? '');
            $sessionTz = $sessionTz === '' ? $timezone : $sessionTz;

            if (! empty($row['start_at'])) {
                $dates[] = TimeService::localDate(TimeService::fromStorage((string) $row['start_at']), $sessionTz);
            } elseif (! empty($row['planned_date'])) {
                $dates[] = (string) $row['planned_date'];
            }
        }

        return array_values(array_unique($dates));
    }

    /**
     * True when a cycle that is already Final reaches at or after $fromDate
     * ($strict = false) or strictly after it ($strict = true).
     */
    private static function hasFinalCycleAfter(
        BaseConnection $db,
        int $groupId,
        string $today,
        string $fromDate,
        bool $strict
    ): bool {
        $builder = $db->table('cycles')
            ->select('start_date, end_date')
            ->where('group_id', $groupId);

        if ($strict) {
            $builder->where('end_date >', $fromDate);
        } else {
            $builder->where('end_date >=', $fromDate);
        }

        foreach ($builder->get()->getResultArray() as $cycle) {
            // BR-11: siklus Final sesudah cycle_end + 1 hari pukul 23.59.
            if ($today >= TimeService::addDays((string) $cycle['end_date'], 2)) {
                return true;
            }
        }

        return false;
    }

    public static function groupTimezone(BaseConnection $db, int $groupId): string
    {
        $row = $db->table('groups')->select('timezone')->where('id', $groupId)->get()->getRowArray();

        return (string) ($row['timezone'] ?? config('Auth')->defaultTimezone);
    }
}
