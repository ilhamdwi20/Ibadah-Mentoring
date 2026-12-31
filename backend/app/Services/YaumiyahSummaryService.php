<?php

namespace App\Services;

use App\Libraries\TimeService;
use App\Libraries\YaumiyahRules;
use CodeIgniter\Database\BaseConnection;

/**
 * Ringkasan dan statistik yaumiyah milik peserta sendiri (FR-YMY-01,
 * FR-YMY-06; BR-05, BR-11, BR-21).
 *
 * Non-kompetitif: tidak pernah membaca data peserta lain. Hari halangan
 * netral pada streak (dilewati, tidak memutus).
 */
final class YaumiyahSummaryService
{
    private YaumiyahCalculator $calc;
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null, ?YaumiyahCalculator $calc = null)
    {
        $this->db   = $db ?? db_connect();
        $this->calc = $calc ?? new YaumiyahCalculator($this->db);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $query
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function summary(array $actor, array $query = []): array
    {
        $guard = $this->calc->guardParticipantActor($actor);

        if ($guard !== null) {
            return $guard;
        }

        $userId  = (int) $actor['id'];
        $context = $this->calc->currentContext($userId);

        if ($context === null) {
            return $this->notParticipant();
        }

        $cycle = $context['cycle'];
        $from  = $query['from'] ?? $query['period_start'] ?? null;
        $to    = $query['to'] ?? $query['period_end'] ?? null;

        if ($from !== null || $to !== null) {
            $from = is_string($from) ? $from : '';
            $to   = is_string($to) ? $to : '';

            $errors = [];

            if (! YaumiyahRules::isDate($from)) {
                $errors['from'] = ['from harus berformat YYYY-MM-DD.'];
            }

            if (! YaumiyahRules::isDate($to)) {
                $errors['to'] = ['to harus berformat YYYY-MM-DD.'];
            }

            if ($errors === [] && $from > $to) {
                $errors['to'] = ['to harus sama dengan atau sesudah from.'];
            }

            if ($errors === [] && TimeService::diffDays($from, $to) > 366) {
                $errors['to'] = ['Rentang tanggal maksimal 366 hari.'];
            }

            if ($errors !== []) {
                return $this->validation($errors);
            }
        } else {
            $from = (string) $cycle['start_date'];
            $to   = (string) $cycle['end_date'];
        }

        $groupId = (int) $context['group_id'];
        $computed = $this->calc->compute($userId, $groupId, $from, $to);

        $isCurrentCycle = $from === (string) $cycle['start_date'] && $to === (string) $cycle['end_date'];
        $statusLabel    = $isCurrentCycle
            ? 'Sementara'
            : $this->calc->periodStatus($groupId, $from, $to);

        return [
            'ok'   => true,
            'data' => [
                'group_id'      => $groupId,
                'cycle'         => $this->presentCycle($cycle),
                'period_start'  => $from,
                'period_end'    => $to,
                'status_label'  => $statusLabel,
                'eligible_days' => $computed['eligible_days'],
                'halangan_days' => $computed['halangan_days'],
                'filled_days'   => $computed['filled_days'],
                'components'    => $this->presentComponents($computed['components']),
            ],
        ];
    }

    /**
     * Statistik pribadi dan streak (FR-YMY-06).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, data?: array<string, mixed>}
     */
    public function stats(array $actor): array
    {
        $guard = $this->calc->guardParticipantActor($actor);

        if ($guard !== null) {
            return $guard;
        }

        $userId  = (int) $actor['id'];
        $context = $this->calc->currentContext($userId);

        if ($context === null) {
            return $this->notParticipant();
        }

        $today = (string) $context['today'];
        $cycle = $context['cycle'];

        $memberships = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->orderBy('joined_date', 'ASC')
            ->get()
            ->getResultArray();

        $eligible = [];

        foreach ($memberships as $membership) {
            $start = (string) $membership['joined_date'];

            if ($start > $today) {
                continue;
            }

            $end = $membership['left_date'] === null
                ? $today
                : min($today, (string) $membership['left_date']);

            for ($d = $start; $d <= $end; $d = TimeService::addDays($d, 1)) {
                $eligible[$d] = true;
            }
        }

        ksort($eligible);
        $eligibleDates = array_keys($eligible);
        $milestone     = $eligibleDates === [] ? null : $eligibleDates[0];
        $halangan      = $milestone === null ? [] : $this->calc->halanganDates($userId, $milestone, $today);

        $filled = [];
        $pages  = [];

        if ($milestone !== null) {
            $logs = $this->db->table('yaumiyah_daily_logs')
                ->where('user_id', $userId)
                ->where('log_date >=', $milestone)
                ->where('log_date <=', $today)
                ->get()
                ->getResultArray();

            foreach ($logs as $log) {
                foreach (YaumiyahRules::LOG_COMPONENTS as $component) {
                    if ($log[$component] !== null) {
                        $filled[(string) $log['log_date']] = true;
                        break;
                    }
                }
            }

            $entries = $this->db->table('tilawah_entries')
                ->select('log_date, SUM(pages) AS total_pages')
                ->where('user_id', $userId)
                ->where('deleted_at IS NULL', null, false)
                ->where('log_date >=', $milestone)
                ->where('log_date <=', $today)
                ->groupBy('log_date')
                ->get()
                ->getResultArray();

            foreach ($entries as $entry) {
                $filled[(string) $entry['log_date']] = true;
                $pages[(string) $entry['log_date']]  = (int) $entry['total_pages'];
            }
        }

        $eligibleCount = count($eligibleDates);
        $halanganCount = 0;
        $filledCount   = 0;
        $tilawahPages  = 0;

        foreach ($eligibleDates as $date) {
            if (isset($halangan[$date])) {
                $halanganCount++;
            }

            if (isset($filled[$date])) {
                $filledCount++;
            }

            $tilawahPages += $pages[$date] ?? 0;
        }

        // Streak terpanjang: berurutan naik; hari halangan dilewati.
        $longest = 0;
        $run     = 0;
        $cursor  = $eligibleDates === [] ? null : $eligibleDates[0];
        $last    = $eligibleDates === [] ? null : $eligibleDates[count($eligibleDates) - 1];

        if ($cursor !== null && $last !== null) {
            for ($d = $cursor; $d <= $last; $d = TimeService::addDays($d, 1)) {
                if (! isset($eligible[$d])) {
                    $run = 0;

                    continue;
                }

                if (isset($halangan[$d])) {
                    continue;
                }

                if (isset($filled[$d])) {
                    $run++;

                    if ($run > $longest) {
                        $longest = $run;
                    }
                } else {
                    $run = 0;
                }
            }
        }

        // Streak berjalan: hitung mundur dari hari ini; hari ini yang belum
        // diisi belum memutus streak, hari halangan dilewati.
        $current = 0;

        for ($i = count($eligibleDates) - 1; $i >= 0; $i--) {
            $date = $eligibleDates[$i];

            if (isset($halangan[$date])) {
                continue;
            }

            if ($date === $today && ! isset($filled[$date])) {
                continue;
            }

            if (isset($filled[$date])) {
                $current++;

                continue;
            }

            break;
        }

        return [
            'ok'   => true,
            'data' => [
                'as_of'          => $today,
                'timezone'       => (string) $context['timezone'],
                'cycle'          => $this->presentCycle($cycle),
                'streak'         => $current,
                'longest_streak' => $longest,
                'eligible_days'  => $eligibleCount,
                'halangan_days'  => $halanganCount,
                'filled_days'    => $filledCount,
                'tilawah_pages'  => $tilawahPages,
            ],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $components
     *
     * @return array<string, array<string, mixed>>
     */
    private function presentComponents(array $components): array
    {
        $out = [];

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $item = $components[$component];
            $out[$component] = [
                'label'           => YaumiyahRules::formatExact($item['achievement']),
                'achievement'     => $item['achievement'],
                'adjusted_target' => $item['adjusted_target'],
                'realization'     => $item['realization'],
                'assessed'        => $item['assessed'],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $cycle
     *
     * @return array<string, mixed>
     */
    private function presentCycle(array $cycle): array
    {
        return [
            'id'            => (int) $cycle['id'],
            'group_id'      => (int) $cycle['group_id'],
            'start_date'    => (string) $cycle['start_date'],
            'end_date'      => (string) $cycle['end_date'],
            'is_transition' => (bool) $cycle['is_transition'],
        ];
    }

    /**
     * @param array<string, list<string>> $fields
     *
     * @return array{ok: false, error: string, status: int, message: string, fields: array<string, list<string>>}
     */
    private function validation(array $fields): array
    {
        return [
            'ok'      => false,
            'error'   => 'VALIDATION_ERROR',
            'status'  => 422,
            'message' => 'Parameter tidak valid.',
            'fields'  => $fields,
        ];
    }

    /**
     * @return array{ok: false, error: string, status: int, message: string}
     */
    private function notParticipant(): array
    {
        return [
            'ok'      => false,
            'error'   => 'NOT_PARTICIPANT',
            'status'  => 422,
            'message' => 'Akun belum menjadi peserta aktif pada kelompok.',
        ];
    }
}
