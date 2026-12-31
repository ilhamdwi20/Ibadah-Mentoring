<?php

namespace App\Services;

use App\Libraries\CycleService;
use App\Libraries\TimeService;
use App\Libraries\YaumiyahRules;
use CodeIgniter\Database\BaseConnection;

/**
 * Perhitungan yaumiyah (BR-01, BR-02, BR-04, BR-05, BR-11, BR-16, BR-21).
 *
 * Satu tempat untuk keanggotaan, hari eligible, hari halangan, target
 * berversi per siklus, pengaturan berversi, dan capaian per komponen.
 */
final class YaumiyahCalculator
{
    private BaseConnection $db;
    private CycleService $cycles;

    /** @var array<int, array<string, mixed>|null> */
    private array $groupCache = [];

    public function __construct(?BaseConnection $db = null, ?CycleService $cycles = null)
    {
        $this->db     = $db ?? db_connect();
        $this->cycles = $cycles ?? new CycleService($this->db);
    }

    public function db(): BaseConnection
    {
        return $this->db;
    }

    public function cycles(): CycleService
    {
        return $this->cycles;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function group(int $groupId): ?array
    {
        if (! array_key_exists($groupId, $this->groupCache)) {
            $this->groupCache[$groupId] = $this->db->table('groups')->where('id', $groupId)->get()->getRowArray();
        }

        return $this->groupCache[$groupId];
    }

    public function groupTimezone(int $groupId): string
    {
        $group = $this->group($groupId);

        return (string) ($group['timezone'] ?? config('Auth')->defaultTimezone);
    }

    public function user(int $userId): ?array
    {
        return $this->db->table('users')->where('id', $userId)->get()->getRowArray();
    }

    /**
     * Keanggotaan pengguna pada tanggal tertentu (BR-02, batas inklusif).
     *
     * @return array<string, mixed>|null
     */
    public function membershipOn(int $userId, string $date): ?array
    {
        return $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('joined_date <=', $date)
            ->groupStart()
                ->where('left_date', null)
                ->orWhere('left_date >=', $date)
            ->groupEnd()
            ->orderBy('joined_date', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
    }

    /**
     * Keanggotaan aktif pada hari ini (left_date kosong).
     *
     * @return array<string, mixed>|null
     */
    public function activeMembership(int $userId, string $today): ?array
    {
        return $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('joined_date <=', $today)
            ->where('left_date IS NULL', null, false)
            ->orderBy('joined_date', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
    }

    /**
     * Keanggotaan aktif terbaru (dipakai untuk menentukan zona waktu pengguna).
     *
     * @return array<string, mixed>|null
     */
    public function latestMembership(int $userId): ?array
    {
        return $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->orderBy('joined_date', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
    }

    /**
     * Konteks tanggal untuk penulisan log/tilawah: grup pada tanggal itu bila
     * ada, selain itu grup keanggotaan terakhir; "hari ini" di zona grup itu.
     *
     * @return array{membership: array<string, mixed>|null, group_id: int|null, timezone: string, today: string}
     */
    public function writeContext(int $userId, string $date): array
    {
        $membership = $this->membershipOn($userId, $date);

        if ($membership === null) {
            $membership = $this->latestMembership($userId);
        }

        $groupId  = $membership === null ? null : (int) $membership['group_id'];
        $timezone = $groupId === null
            ? (string) config('Auth')->defaultTimezone
            : $this->groupTimezone($groupId);

        return [
            'membership' => $membership,
            'group_id'   => $groupId,
            'timezone'   => $timezone,
            'today'      => TimeService::today($timezone),
        ];
    }

    /**
     * Konteks siklus berjalan peserta (grup aktif hari ini di zona grup).
     *
     * @return array{membership: array<string, mixed>, group_id: int, timezone: string, today: string, cycle: array<string, mixed>}|null
     */
    public function currentContext(int $userId): ?array
    {
        $latest = $this->latestMembership($userId);

        if ($latest === null) {
            return null;
        }

        $timezone   = $this->groupTimezone((int) $latest['group_id']);
        $today      = TimeService::today($timezone);
        $membership = $this->membershipOn($userId, $today);

        if ($membership === null) {
            return null;
        }

        $groupId = (int) $membership['group_id'];
        $cycle   = $this->cycles->ensureCycleForDate($groupId, $today);

        return [
            'membership' => $membership,
            'group_id'   => $groupId,
            'timezone'   => $this->groupTimezone($groupId),
            'today'      => TimeService::today($this->groupTimezone($groupId)),
            'cycle'      => $cycle,
        ];
    }

    /**
     * Kerangka kesalahan untuk aktor yang bukan peserta.
     *
     * @param array<string, mixed> $actor
     *
     * @return array<string, mixed>|null
     */
    public function guardParticipantActor(array $actor): ?array
    {
        if (($actor['role'] ?? '') !== 'user') {
            return [
                'ok'      => false,
                'error'   => 'FORBIDDEN',
                'status'  => 403,
                'message' => 'Endpoint ini hanya untuk peserta.',
            ];
        }

        return null;
    }

    /**
     * Nilai pengaturan yang berlaku pada tanggal (BR-18: effective_from
     * terbaru yang tidak melewati tanggal).
     */
    public function settingValue(string $key, string $date, ?string $default = null): ?string
    {
        $row = $this->db->table('app_settings')
            ->where('key', $key)
            ->where('effective_from <=', $date)
            ->orderBy('effective_from', 'DESC')
            ->get()
            ->getRowArray();

        if ($row === null || $row['value'] === null) {
            return $default;
        }

        return (string) $row['value'];
    }

    /**
     * Jumlah halaman mushaf acuan (PO-21); null bila belum diatur.
     */
    public function mushafTotalPages(string $date): ?int
    {
        $value = $this->settingValue('mushaf_total_pages', $date);

        if ($value === null || (int) $value < 1) {
            return null;
        }

        return (int) $value;
    }

    public function excludesTilawah(string $cycleStart): bool
    {
        return $this->settingValue('halangan_excludes_tilawah', $cycleStart, '1') === '1';
    }

    public function excludesMatsurat(string $cycleStart): bool
    {
        return $this->settingValue('halangan_excludes_matsurat', $cycleStart, '1') === '1';
    }

    /**
     * Target yang berlaku untuk satu siklus (BR-16): effective_cycle_start
     * terbaru yang tidak melewati awal siklus; bila belum ada, target pertama.
     * Komponen tanpa target bernilai 0, kecuali jamaah selalu 5.
     */
    public function targetForCycle(int $userId, string $component, string $cycleStart): int
    {
        if ($component === 'jamaah') {
            return 5;
        }

        $rows = $this->db->table('yaumiyah_targets')
            ->where('user_id', $userId)
            ->where('component', $component)
            ->orderBy('effective_cycle_start', 'ASC')
            ->get()
            ->getResultArray();

        if ($rows === []) {
            return 0;
        }

        $chosen = $rows[0];

        foreach ($rows as $row) {
            if ((string) $row['effective_cycle_start'] <= $cycleStart) {
                $chosen = $row;
            }
        }

        return (int) $chosen['value'];
    }

    /**
     * Daftar tanggal eligible pengguna di satu kelompok pada rentang tanggal.
     *
     * @return array<string, true> tanggal Y-m-d => true
     */
    public function eligibleDates(int $userId, int $groupId, string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }

        $segments = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('group_id', $groupId)
            ->where('joined_date <=', $to)
            ->groupStart()
                ->where('left_date', null)
                ->orWhere('left_date >=', $from)
            ->groupEnd()
            ->orderBy('joined_date', 'ASC')
            ->get()
            ->getResultArray();

        $dates = [];

        foreach ($segments as $segment) {
            $start = max($from, (string) $segment['joined_date']);
            $end   = min($to, $segment['left_date'] === null ? $to : (string) $segment['left_date']);

            if ($start > $end) {
                continue;
            }

            for ($d = $start; $d <= $end; $d = TimeService::addDays($d, 1)) {
                $dates[$d] = true;
            }
        }

        ksort($dates);

        return $dates;
    }

    /**
     * Tanggal halangan milik pengguna pada rentang (hanya yang belum dihapus).
     *
     * @return array<string, true>
     */
    public function halanganDates(int $userId, string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }

        $periods = $this->db->table('halangan_periods')
            ->where('user_id', $userId)
            ->where('deleted_at IS NULL', null, false)
            ->where('start_date <=', $to)
            ->groupStart()
                ->where('end_date', null)
                ->orWhere('end_date >=', $from)
            ->groupEnd()
            ->get()
            ->getResultArray();

        $dates = [];

        foreach ($periods as $period) {
            $start = max($from, (string) $period['start_date']);
            $end   = min($to, $period['end_date'] === null ? $to : (string) $period['end_date']);

            if ($start > $end) {
                continue;
            }

            for ($d = $start; $d <= $end; $d = TimeService::addDays($d, 1)) {
                $dates[$d] = true;
            }
        }

        ksort($dates);

        return $dates;
    }

    public function isHalanganOn(int $userId, string $date): bool
    {
        $row = $this->db->table('halangan_periods')
            ->where('user_id', $userId)
            ->where('deleted_at IS NULL', null, false)
            ->where('start_date <=', $date)
            ->groupStart()
                ->where('end_date', null)
                ->orWhere('end_date >=', $date)
            ->groupEnd()
            ->get()
            ->getRowArray();

        return $row !== null;
    }

    /**
     * Siklus yang beririsan dengan rentang tanggal.
     *
     * @return list<array<string, mixed>>
     */
    public function cyclesForRange(int $groupId, string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }

        // BR-17: siklus dibuat saat log atau laporan memerlukannya. Pastikan
        // seluruh rentang tertutup siklus agar hari tanpa log tidak hilang
        // dari perhitungan laporan bulanan/tahunan.
        $cursor = $from;

        while ($cursor <= $to) {
            $cycle = $this->cycles->findCycleForDate($groupId, $cursor);

            if ($cycle === null) {
                $cycle = $this->cycles->ensureCycleForDate($groupId, $cursor);
            }

            $end = (string) $cycle['end_date'];

            if ($end < $cursor) {
                break;
            }

            $cursor = TimeService::addDays($end, 1);
        }

        return $this->db->table('cycles')
            ->where('group_id', $groupId)
            ->where('start_date <=', $to)
            ->where('end_date >=', $from)
            ->orderBy('start_date', 'ASC')
            ->get()
            ->getResultArray();
    }

    /**
     * Potongan periode per siklus yang beririsan, lengkap dengan tanggal
     * eligible dan halangan pengguna di dalam irisan tersebut.
     *
     * @return list<array{cycle: array<string, mixed>, from: string, to: string, eligible_dates: list<string>, halangan_dates: array<string, true>, eligible_count: int, halangan_count: int}>
     */
    public function slices(int $userId, int $groupId, string $periodStart, string $periodEnd): array
    {
        $slices = [];

        foreach ($this->cyclesForRange($groupId, $periodStart, $periodEnd) as $cycle) {
            $from = max($periodStart, (string) $cycle['start_date']);
            $to   = min($periodEnd, (string) $cycle['end_date']);

            if ($from > $to) {
                continue;
            }

            $eligible = $this->eligibleDates($userId, $groupId, $from, $to);
            $halangan = $this->halanganDates($userId, $from, $to);
            $halanganEligible = [];

            foreach ($eligible as $date => $_) {
                if (isset($halangan[$date])) {
                    $halanganEligible[$date] = true;
                }
            }

            $slices[] = [
                'cycle'           => $cycle,
                'from'            => $from,
                'to'              => $to,
                'eligible_dates'  => array_keys($eligible),
                'halangan_dates'  => $halanganEligible,
                'eligible_count'  => count($eligible),
                'halangan_count'  => count($halanganEligible),
            ];
        }

        return $slices;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function logsMap(int $userId, int $groupId, string $from, string $to): array
    {
        $rows = $this->db->table('yaumiyah_daily_logs')
            ->where('user_id', $userId)
            ->where('group_id_snapshot', $groupId)
            ->where('log_date >=', $from)
            ->where('log_date <=', $to)
            ->get()
            ->getResultArray();

        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row['log_date']] = $row;
        }

        return $map;
    }

    /**
     * Total halaman tilawah per tanggal (entri belum dihapus).
     *
     * @return array<string, int>
     */
    public function tilawahMap(int $userId, int $groupId, string $from, string $to): array
    {
        $rows = $this->db->table('tilawah_entries')
            ->select('log_date, SUM(pages) AS total_pages')
            ->where('user_id', $userId)
            ->where('group_id_snapshot', $groupId)
            ->where('deleted_at IS NULL', null, false)
            ->where('log_date >=', $from)
            ->where('log_date <=', $to)
            ->groupBy('log_date')
            ->get()
            ->getResultArray();

        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row['log_date']] = (int) $row['total_pages'];
        }

        return $map;
    }

    /**
     * Status periode yaumiyah (BR-11): siklus Final sesudah cycle_end + 1 hari
     * pukul 23.59 waktu kelompok; bulanan/tahunan Final setelah semua siklus
     * yang beririsan Final. Selain itu Sementara.
     */
    public function periodStatus(int $groupId, string $periodStart, string $periodEnd): string
    {
        $today = TimeService::today($this->groupTimezone($groupId));

        if ($periodEnd >= $today) {
            return 'Sementara';
        }

        $cycles = $this->cyclesForRange($groupId, $periodStart, $periodEnd);

        if ($cycles === []) {
            return 'Sementara';
        }

        foreach ($cycles as $cycle) {
            if ($today < TimeService::addDays((string) $cycle['end_date'], 2)) {
                return 'Sementara';
            }
        }

        return 'Final';
    }

    /**
     * Hitung capaian yaumiyah pengguna pada kelompok dan rentang tanggal
     * (BR-04, BR-05, BR-11, BR-21).
     *
     * @return array{period_start: string, period_end: string, cycles: int, eligible_days: int, halangan_days: int, filled_days: int, components: array<string, array{adjusted_target: int|float, realization: int, achievement: float|null, assessed: bool, days: int, target_chain: list<array{cycle_start: string, target: int, days: int}>}>}
     */
    public function compute(int $userId, int $groupId, string $periodStart, string $periodEnd): array
    {
        $slices = $this->slices($userId, $groupId, $periodStart, $periodEnd);
        $logs   = $this->logsMap($userId, $groupId, $periodStart, $periodEnd);
        $pages  = $this->tilawahMap($userId, $groupId, $periodStart, $periodEnd);

        $adjustedAcc  = array_fill_keys(YaumiyahRules::COMPONENTS, 0.0);
        $realization  = array_fill_keys(YaumiyahRules::COMPONENTS, 0);
        $componentDays = array_fill_keys(YaumiyahRules::COMPONENTS, 0);
        $targetChains = array_fill_keys(YaumiyahRules::COMPONENTS, []);

        $eligibleTotal = 0;
        $halanganTotal = 0;
        $filledDates   = [];

        foreach ($slices as $slice) {
            $cycleStart      = (string) $slice['cycle']['start_date'];
            $excludesTilawah = $this->excludesTilawah($cycleStart);
            $excludesMatsurat = $this->excludesMatsurat($cycleStart);

            $eligibleCount = $slice['eligible_count'];
            $halanganCount = $slice['halangan_count'];
            $eligibleTotal += $eligibleCount;
            $halanganTotal += $halanganCount;

            $sliceDays = [];

            foreach (YaumiyahRules::COMPONENTS as $component) {
                $excluded = YaumiyahRules::isExcluded($component, $excludesTilawah, $excludesMatsurat);
                $days     = $excluded ? $eligibleCount - $halanganCount : $eligibleCount;
                $sliceDays[$component] = $days;
                $componentDays[$component] += $days;

                $target = $this->targetForCycle($userId, $component, $cycleStart);
                $targetChains[$component][] = [
                    'cycle_start' => $cycleStart,
                    'target'      => $target,
                    'days'        => $days,
                ];
                $adjustedAcc[$component] += $target * $days / 7.0;
            }

            foreach ($slice['eligible_dates'] as $date) {
                $isHalangan = isset($slice['halangan_dates'][$date]);
                $log        = $logs[$date] ?? null;

                if ($log !== null) {
                    foreach (YaumiyahRules::LOG_COMPONENTS as $component) {
                        if ($log[$component] === null) {
                            continue;
                        }

                        $excluded = YaumiyahRules::isExcluded($component, $excludesTilawah, $excludesMatsurat);

                        if ($isHalangan && $excluded) {
                            continue;
                        }

                        $realization[$component] += (int) $log[$component];
                    }
                }

                $dayPages = $pages[$date] ?? 0;

                if (! ($isHalangan && $excludesTilawah)) {
                    $realization['tilawah'] += $dayPages;
                }

                // BR-21: hari terisi adalah hari eligible dengan minimal satu
                // komponen atau entri tilawah.
                $hasComponent = false;

                if ($log !== null) {
                    foreach (YaumiyahRules::LOG_COMPONENTS as $component) {
                        if ($log[$component] !== null) {
                            $hasComponent = true;
                            break;
                        }
                    }
                }

                if ($hasComponent || array_key_exists($date, $pages)) {
                    $filledDates[$date] = true;
                }
            }
        }

        $components = [];

        foreach (YaumiyahRules::COMPONENTS as $component) {
            if ($component === 'jamaah') {
                $adjusted = 5 * $componentDays['jamaah'];
            } elseif ($component === 'tilawah') {
                $adjusted = round($adjustedAcc[$component], 1);
            } else {
                $adjusted = (int) round($adjustedAcc[$component]);
            }

            $days = $componentDays[$component];

            if ($days <= 0 || $adjusted <= 0) {
                $achievement = null;
                $assessed    = false;
            } else {
                $achievement = round($realization[$component] / $adjusted * 100, 4);
                $assessed    = true;
            }

            $components[$component] = [
                'adjusted_target' => $adjusted,
                'realization'     => $realization[$component],
                'achievement'     => $achievement,
                'assessed'        => $assessed,
                'days'            => $days,
                'target_chain'    => $targetChains[$component],
            ];
        }

        return [
            'period_start'  => $periodStart,
            'period_end'    => $periodEnd,
            'cycles'        => count($slices),
            'eligible_days' => $eligibleTotal,
            'halangan_days' => $halanganTotal,
            'filled_days'   => count($filledDates),
            'components'    => $components,
        ];
    }

    public function isDate(string $value): bool
    {
        return YaumiyahRules::isDate($value);
    }
}
