<?php

namespace App\Services;

use App\Libraries\AttendanceStatus;
use App\Libraries\CycleService;
use App\Libraries\GroupScope;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Laporan kehadiran (FR-MNT-13, FR-RPT-01, 04, 06; BR-10, BR-11).
 *
 * Persentase = Hadir / jumlah sesi closed yang tidak dibatalkan di mana
 * pengguna adalah peserta (BR-10). Tanpa sesi -> "—" bukan 0%.
 *
 * Label status mengikuti BR-11: Sementara sampai semua siklus yang beririsan
 * berstatus Final; sesudahnya Final.
 */
final class AttendanceReportService
{
    private BaseConnection $db;
    private GroupScope $scope;
    private CycleService $cycles;
    private AttendanceService $attendance;

    public function __construct(
        ?BaseConnection $db = null,
        ?GroupScope $scope = null,
        ?CycleService $cycles = null,
        ?AttendanceService $attendance = null
    ) {
        $this->db         = $db ?? db_connect();
        $this->scope      = $scope ?? new GroupScope($this->db);
        $this->cycles     = $cycles ?? new CycleService($this->db);
        $this->attendance = $attendance ?? new AttendanceService($this->db, $this->scope, null, null);
    }

    /**
     * Rekap kehadiran per peserta dalam rentang tanggal lokal (BR-10, BR-11).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, report?: array<string, mixed>}
     */
    public function build(array $actor, int $groupId, string $periodType, string $periodStart, string $periodEnd): array
    {
        // SEC-02: kelompok di luar cakupan -> 404.
        if (! $this->scope->canManageGroup($actor, $groupId)) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if (! in_array($periodType, ['cycle', 'monthly', 'yearly'], true)) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['period_type' => ['period_type harus cycle, monthly, atau yearly.']],
            ];
        }

        $errors = [];

        if (! $this->isDate($periodStart)) {
            $errors['period_start'] = ['period_start harus berformat YYYY-MM-DD.'];
        }

        if (! $this->isDate($periodEnd)) {
            $errors['period_end'] = ['period_end harus berformat YYYY-MM-DD.'];
        }

        if ($errors === [] && $periodStart > $periodEnd) {
            $errors['period_end'] = ['period_end harus sama dengan atau sesudah period_start.'];
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        $sessions = $this->closedSessions($groupId, $periodStart, $periodEnd);

        // BR-10: pembagi tiap peserta hanya sesi closed di mana ia adalah
        // peserta pada tanggal sesi (BR-02). Peserta yang bergabung di tengah
        // periode tidak dihitung untuk sesi sebelum ia bergabung, dan peserta
        // yang keluar di tengah periode tetap tampil untuk sesi yang diikutinya.
        $participants       = [];
        $eligibleBySession  = [];

        foreach ($sessions as $session) {
            $sessionId = (int) $session['id'];
            $eligible  = $this->attendance->eligibleParticipantIds($groupId, (string) $session['planned_date']);
            $eligibleBySession[$sessionId] = array_fill_keys($eligible, true);

            foreach ($eligible as $userId) {
                $participants[$userId] = true;
            }
        }

        // Peserta yang aktif pada akhir periode tetap tampil; tanpa sesi
        // yang diikutinya, persentasenya "—" (bukan 0%).
        foreach ($this->attendance->eligibleParticipantIds($groupId, $periodEnd) as $userId) {
            $participants[$userId] = true;
        }

        ksort($participants);

        $rows = [];

        foreach (array_keys($participants) as $userId) {
            $userSessionIds = [];

            foreach ($sessions as $session) {
                $sessionId = (int) $session['id'];

                if (isset($eligibleBySession[$sessionId][$userId])) {
                    $userSessionIds[] = $sessionId;
                }
            }

            $counts = $this->countsFor($userId, $userSessionIds);
            $closed = count($userSessionIds);

            $rows[] = [
                'user_id'    => $userId,
                'name'       => $this->userName($userId),
                'hadir'      => $counts[AttendanceStatus::PRESENT],
                'izin'       => $counts[AttendanceStatus::EXCUSED],
                'sakit'      => $counts[AttendanceStatus::SICK],
                'alpa'       => $counts[AttendanceStatus::ABSENT],
                'terlambat'  => $counts['late'],
                'sesi_closed' => $closed,
                // BR-10: tanpa sesi -> "—" (bukan 0%).
                'percentage' => $closed === 0
                    ? null
                    : round($counts[AttendanceStatus::PRESENT] / $closed * 100, 2),
                'percentage_label' => $closed === 0
                    ? '—'
                    : number_format($counts[AttendanceStatus::PRESENT] / $closed * 100, 1) . '%',
            ];
        }

        $status = $this->periodStatus($groupId, $periodStart, $periodEnd);

        return [
            'ok'     => true,
            'report' => [
                'group_id'      => $groupId,
                'group_name'    => $this->groupName($groupId),
                'period_type'   => $periodType,
                'period_start'  => $periodStart,
                'period_end'    => $periodEnd,
                'status_label'  => $status,
                'method'        => 'Hadir dibagi jumlah sesi closed yang tidak dibatalkan.',
                'generated_at'  => TimeService::toStorage(TimeService::now()),
                'sessions'      => count($sessions),
                'session_rows'  => $this->sessionRows($sessions),
                'rows'          => $rows,
            ],
        ];
    }

    /**
     * FR-MNT-12: baris ringkas per sesi untuk layar sesi dan laporan.
     *
     * Selisih = headcount fisik - jumlah hadir sistem. Bila headcount belum
     * diisi, laporan menulis "Jumlah belum dikonfirmasi".
     *
     * @param list<array<string, mixed>> $sessions
     *
     * @return list<array<string, mixed>>
     */
    private function sessionRows(array $sessions): array
    {
        $rows = [];

        foreach ($sessions as $session) {
            $sessionId  = (int) $session['id'];
            $headcount  = $session['headcount'] === null ? null : (int) $session['headcount'];
            $hadirCount = $this->db->table('mentoring_attendances')
                ->where('session_id', $sessionId)
                ->where('status', AttendanceStatus::PRESENT)
                ->countAllResults();

            $difference = $headcount === null ? null : $headcount - $hadirCount;

            $rows[] = [
                'id'               => $sessionId,
                'date'             => $session['planned_date'],
                'title'            => $session['title'],
                'speaker'          => $session['speaker'],
                'notes'            => $session['notes'],
                'headcount'        => $headcount,
                'hadir_count'      => $hadirCount,
                'difference'       => $difference,
                'headcount_label'  => $headcount === null
                    ? 'Jumlah belum dikonfirmasi'
                    : (string) $difference,
            ];
        }

        return $rows;
    }

    /**
     * FR-RPT-04: peserta yang perlu disapa (BR-13).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, user_ids?: list<int>}
     */
    public function needsGreeting(array $actor, int $groupId): array
    {
        if (! $this->scope->canManageGroup($actor, $groupId)) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        return ['ok' => true, 'user_ids' => $this->attendance->consecutiveAbsentParticipantIds($groupId)];
    }

    /**
     * Sesi closed yang tidak dibatalkan dalam rentang tanggal lokal start_at.
     *
     * @return list<array<string, mixed>>
     */
    private function closedSessions(int $groupId, string $from, string $to): array
    {
        $timezone = $this->groupTimezone($groupId);

        // start_at disimpan UTC; batas hari lokal dikonversi ke UTC.
        $fromUtc = $this->localDateBoundaryToUtc($from, $timezone, '00:00:00');
        $toUtc   = $this->localDateBoundaryToUtc($to, $timezone, '23:59:59');

        return $this->db->table('mentoring_sessions')
            ->where('group_id', $groupId)
            ->where('status', 'closed')
            ->where('start_at >=', $fromUtc)
            ->where('start_at <=', $toUtc)
            ->get()
            ->getResultArray();
    }

    /**
     * Hitung status kehadiran seorang peserta pada kumpulan sesi.
     *
     * @param list<int> $sessionIds
     *
     * @return array<string, int>
     */
    private function countsFor(int $userId, array $sessionIds): array
    {
        $counts = [
            AttendanceStatus::PRESENT => 0,
            AttendanceStatus::EXCUSED => 0,
            AttendanceStatus::SICK    => 0,
            AttendanceStatus::ABSENT  => 0,
            'late'                    => 0,
        ];

        if ($sessionIds === []) {
            return $counts;
        }

        $rows = $this->db->table('mentoring_attendances')
            ->select('status, is_late')
            ->where('user_id', $userId)
            ->whereIn('session_id', $sessionIds)
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            $status = (string) $row['status'];

            if (isset($counts[$status])) {
                $counts[$status]++;
            }

            if ((int) $row['is_late'] === 1) {
                $counts['late']++;
            }
        }

        return $counts;
    }

    /**
     * BR-11: status Final bila semua siklus yang beririsan sudah berakhir dan
     * semua sesinya closed atau cancelled. Selain itu Sementara.
     */
    private function periodStatus(int $groupId, string $periodStart, string $periodEnd): string
    {
        $cycles = $this->cycles->listCycles($groupId, $periodStart, $periodEnd);

        if ($cycles === []) {
            return 'Sementara';
        }

        $today = TimeService::today($this->groupTimezone($groupId));

        foreach ($cycles as $cycle) {
            if ((string) $cycle['end_date'] >= $today) {
                return 'Sementara';
            }
        }

        // Kehadiran: semua sesi pada periode itu harus sudah closed atau cancelled.
        $open = $this->db->table('mentoring_sessions')
            ->where('group_id', $groupId)
            ->where('status', 'scheduled')
            ->where('planned_date >=', $periodStart)
            ->where('planned_date <=', $periodEnd)
            ->countAllResults();

        if ($open > 0) {
            return 'Sementara';
        }

        return 'Final';
    }

    private function groupTimezone(int $groupId): string
    {
        $row = $this->db->table('groups')->select('timezone')->where('id', $groupId)->get()->getRowArray();

        return (string) ($row['timezone'] ?? config('Auth')->defaultTimezone);
    }

    private function localDateBoundaryToUtc(string $date, string $timezone, string $time): string
    {
        $moment = new \DateTimeImmutable($date . ' ' . $time, new \DateTimeZone($timezone));

        return TimeService::toStorage($moment);
    }

    private function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function userName(int $userId): string
    {
        $row = $this->db->table('users')->select('name')->where('id', $userId)->get()->getRowArray();

        return (string) ($row['name'] ?? '');
    }

    private function groupName(int $groupId): string
    {
        $row = $this->db->table('groups')->select('name')->where('id', $groupId)->get()->getRowArray();

        return (string) ($row['name'] ?? '');
    }

    /**
     * Daftar sesi closed pada rentang, urut waktu, untuk lembar Absensi.
     *
     * @return list<array<string, mixed>>
     */
    public function closedSessionsForExport(int $groupId, string $periodStart, string $periodEnd): array
    {
        $rows = $this->closedSessions($groupId, $periodStart, $periodEnd);

        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['start_at'], (string) $b['start_at']));

        return $rows;
    }
}
