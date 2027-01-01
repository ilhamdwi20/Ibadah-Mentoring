<?php

namespace App\Services;

use App\Libraries\AttendanceStatus;
use App\Libraries\AuditLogger;
use App\Libraries\CycleService;
use App\Libraries\GroupScope;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Laporan kehadiran (FR-MNT-13, FR-RPT-01, 04, 06; BR-10, BR-11, BR-18).
 *
 * Persentase = Hadir / jumlah sesi closed yang tidak dibatalkan di mana
 * pengguna adalah peserta (BR-10). Tanpa sesi -> "—" bukan 0%.
 *
 * Label status mengikuti BR-11: Sementara sampai semua siklus yang beririsan
 * berstatus Final; sesudahnya Final dan hasilnya dibekukan sebagai snapshot.
 * Koreksi data sesudah Final membuat versi snapshot baru berlabel
 * "Final (dikoreksi)" (BR-18).
 */
final class AttendanceReportService
{
    private BaseConnection $db;
    private GroupScope $scope;
    private CycleService $cycles;
    private AttendanceService $attendance;
    private AuditLogger $audit;

    public function __construct(
        ?BaseConnection $db = null,
        ?GroupScope $scope = null,
        ?CycleService $cycles = null,
        ?AttendanceService $attendance = null,
        ?AuditLogger $audit = null
    ) {
        $this->db         = $db ?? db_connect();
        $this->scope      = $scope ?? new GroupScope($this->db);
        $this->cycles     = $cycles ?? new CycleService($this->db);
        $this->attendance = $attendance ?? new AttendanceService($this->db, $this->scope, null, null);
        $this->audit      = $audit ?? new AuditLogger($this->db);
    }

    /**
     * Rekap kehadiran per peserta dalam rentang tanggal lokal (BR-10, BR-11).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, string|list<string>>, report?: array<string, mixed>}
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

        $status = $this->periodStatus($groupId, $periodStart, $periodEnd);

        if ($status !== 'Final') {
            $report = $this->computeReport($groupId, $periodType, $periodStart, $periodEnd, 'Sementara');

            return ['ok' => true, 'report' => $report];
        }

        $snapshot = $this->freezeReport($groupId, $periodType, $periodStart, $periodEnd);

        return ['ok' => true, 'report' => $snapshot['report']];
    }

    /**
     * Hitung laporan secara langsung dari data sumber.
     *
     * @return array<string, mixed>
     */
    private function computeReport(
        int $groupId,
        string $periodType,
        string $periodStart,
        string $periodEnd,
        string $statusLabel
    ): array {
        $timezone = $this->groupTimezone($groupId);
        $sessions = $this->closedSessions($groupId, $periodStart, $periodEnd);

        // BR-10: pembagi tiap peserta hanya sesi closed di mana ia adalah
        // peserta pada tanggal lokal sesi (BR-02). Peserta yang bergabung di
        // tengah periode tidak dihitung untuk sesi sebelum ia bergabung, dan
        // peserta yang keluar di tengah periode tetap tampil untuk sesi yang
        // diikutinya.
        $participants      = [];
        $eligibleBySession = [];

        foreach ($sessions as $session) {
            $sessionId  = (int) $session['id'];
            $sessionDate = $this->sessionLocalDate($session, $timezone);
            $eligible   = $this->attendance->eligibleParticipantIds($groupId, $sessionDate);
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

        return [
            'group_id'      => $groupId,
            'group_name'    => $this->groupName($groupId),
            'period_type'   => $periodType,
            'period_start'  => $periodStart,
            'period_end'    => $periodEnd,
            'status_label'  => $statusLabel,
            'method'        => 'Hadir dibagi jumlah sesi closed yang tidak dibatalkan.',
            'generated_at'  => TimeService::toStorage(TimeService::now()),
            'sessions'      => count($sessions),
            'session_rows'  => $this->sessionRows($sessions),
            'rows'          => $rows,
        ];
    }

    /**
     * BR-18: bekukan laporan Final. Idempoten selama data sumber sama; koreksi
     * sesudah Final membuat versi baru berlabel "Final (dikoreksi)".
     *
     * @return array{version: int, report: array<string, mixed>, created: bool}
     */
    private function freezeReport(int $groupId, string $periodType, string $periodStart, string $periodEnd): array
    {
        $fresh = $this->computeReport($groupId, $periodType, $periodStart, $periodEnd, 'Final');
        $hash  = $this->sourceHash($groupId, $periodStart, $periodEnd);

        $latest = $this->db->table('report_snapshots')
            ->where('group_id', $groupId)
            ->where('user_id IS NULL', null, false)
            ->where('period_type', $periodType)
            ->where('period_start', $periodStart)
            ->where('period_end', $periodEnd)
            ->orderBy('version', 'DESC')
            ->get()
            ->getRowArray();

        if ($latest !== null) {
            $stored = json_decode((string) $latest['payload'], true);

            if (is_array($stored) && ($stored['source_hash'] ?? null) === $hash && isset($stored['report']) && is_array($stored['report'])) {
                $report = $stored['report'];
                $report['snapshot_version'] = (int) $latest['version'];

                return ['version' => (int) $latest['version'], 'report' => $report, 'created' => false];
            }

            $maxRow = $this->db->table('report_snapshots')
                ->selectMax('version', 'max_version')
                ->where('group_id', $groupId)
                ->where('user_id IS NULL', null, false)
                ->where('period_type', $periodType)
                ->where('period_start', $periodStart)
                ->where('period_end', $periodEnd)
                ->get()
                ->getRowArray();

            $version = (int) ($maxRow['max_version'] ?? 0) + 1;
            $fresh['status_label'] = 'Final (dikoreksi)';
            $fresh['snapshot_version'] = $version;
            $this->insertSnapshot($groupId, $periodType, $periodStart, $periodEnd, $version, $fresh, $hash);

            return ['version' => $version, 'report' => $fresh, 'created' => true];
        }

        $version = 1;
        $fresh['snapshot_version'] = $version;
        $this->insertSnapshot($groupId, $periodType, $periodStart, $periodEnd, $version, $fresh, $hash);

        return ['version' => $version, 'report' => $fresh, 'created' => true];
    }

    /**
     * @param array<string, mixed> $report
     */
    private function insertSnapshot(
        int $groupId,
        string $periodType,
        string $periodStart,
        string $periodEnd,
        int $version,
        array $report,
        string $sourceHash
    ): void {
        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $this->db->table('report_snapshots')->insert([
                'group_id'     => $groupId,
                'user_id'      => null,
                'period_type'  => $periodType,
                'period_start' => $periodStart,
                'period_end'   => $periodEnd,
                'version'      => $version,
                'payload'      => json_encode(['report' => $report, 'source_hash' => $sourceHash], JSON_UNESCAPED_UNICODE),
                'finalized_at' => $stamp,
                'created_at'   => $stamp,
                'updated_at'   => $stamp,
            ]);

            $this->audit->log(null, AuditLogger::REPORT_SNAPSHOT_CREATED, 'report_snapshot', (int) $this->db->insertID(), [
                'period_type'  => $periodType,
                'period_start' => $periodStart,
                'version'      => $version,
                'report'       => 'attendance',
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Sidik data kehadiran yang boleh dikoreksi pembina (absensi, keterangan
     * sesi, headcount). Keanggotaan dan zona waktu sengaja tidak masuk agar
     * snapshot tidak dihitung ulang oleh perubahannya (BR-18).
     */
    private function sourceHash(int $groupId, string $periodStart, string $periodEnd): string
    {
        $sessions = $this->closedSessions($groupId, $periodStart, $periodEnd);
        $sessionIds = array_map(static fn (array $s): int => (int) $s['id'], $sessions);

        $sessionData = [];

        foreach ($sessions as $session) {
            $sessionData[] = [
                'id'           => (int) $session['id'],
                'title'        => $session['title'],
                'speaker'      => $session['speaker'],
                'notes'        => $session['notes'],
                'headcount'    => $session['headcount'],
                'start_at'     => $session['start_at'],
                'planned_date' => $session['planned_date'],
                'status'       => $session['status'],
                'finalized_at' => $session['finalized_at'] ?? null,
            ];
        }

        $attendances = [];

        if ($sessionIds !== []) {
            $rows = $this->db->table('mentoring_attendances')
                ->select('id, session_id, user_id, status, is_late, reason')
                ->whereIn('session_id', $sessionIds)
                ->orderBy('id', 'ASC')
                ->get()
                ->getResultArray();

            foreach ($rows as $row) {
                $attendances[] = $row;
            }
        }

        return hash('sha256', (string) json_encode([
            'period_start' => $periodStart,
            'period_end'   => $periodEnd,
            'sessions'     => $sessionData,
            'attendances'  => $attendances,
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Pembekuan laporan kehadiran (cron harian): semua periode Final yang
     * belum memiliki snapshot dibekukan. Idempoten dan aman diulang.
     *
     * @return array{periods: int, snapshots: int}
     */
    public function freezeDue(): array
    {
        $periods   = 0;
        $snapshots = 0;

        $groups = $this->db->table('groups')->select('id')->orderBy('id', 'ASC')->get()->getResultArray();

        foreach ($groups as $groupRow) {
            $groupId = (int) $groupRow['id'];
            $cycleRows = $this->db->table('cycles')
                ->select('start_date, end_date')
                ->where('group_id', $groupId)
                ->orderBy('start_date', 'ASC')
                ->get()
                ->getResultArray();

            $candidates = [];

            foreach ($cycleRows as $cycle) {
                $start = (string) $cycle['start_date'];
                $end   = (string) $cycle['end_date'];

                $candidates['cycle|' . $start . '|' . $end] = ['cycle', $start, $end];

                $monthCursor = substr($start, 0, 7) . '-01';
                $monthLast   = substr($end, 0, 7) . '-01';

                while ($monthCursor <= $monthLast) {
                    $monthEnd = (new \DateTimeImmutable($monthCursor))->format('Y-m-t');
                    $candidates['monthly|' . $monthCursor] = ['monthly', $monthCursor, $monthEnd];

                    $monthCursor = (new \DateTimeImmutable($monthCursor))
                        ->modify('first day of next month')
                        ->format('Y-m-d');
                }

                $year     = substr($start, 0, 4);
                $lastYear = substr($end, 0, 4);

                while ($year <= $lastYear) {
                    $candidates['yearly|' . $year] = ['yearly', $year . '-01-01', $year . '-12-31'];
                    $year = (string) ((int) $year + 1);
                }
            }

            foreach ($candidates as $candidate) {
                [$periodType, $start, $end] = $candidate;

                if ($this->periodStatus($groupId, $start, $end) !== 'Final') {
                    continue;
                }

                $periods++;
                $snapshot = $this->freezeReport($groupId, $periodType, $start, $end);

                if ($snapshot['created']) {
                    $snapshots++;
                }
            }
        }

        return ['periods' => $periods, 'snapshots' => $snapshots];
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
     * Sesi closed yang tidak dibatalkan dalam rentang tanggal lokal start_at
     * (zona waktu sesi, fallback zona kelompok). BR-01/BR-11.
     *
     * @return list<array<string, mixed>>
     */
    private function closedSessions(int $groupId, string $from, string $to): array
    {
        $timezone = $this->groupTimezone($groupId);

        $rows = $this->db->table('mentoring_sessions')
            ->where('group_id', $groupId)
            ->where('status', 'closed')
            ->get()
            ->getResultArray();

        $filtered = [];

        foreach ($rows as $row) {
            $date = $this->sessionLocalDate($row, $timezone);

            if ($date >= $from && $date <= $to) {
                $filtered[] = $row;
            }
        }

        usort($filtered, static fn (array $a, array $b): int => strcmp((string) $a['start_at'], (string) $b['start_at']));

        return $filtered;
    }

    /**
     * Tanggal lokal sesi berdasarkan start_at dan zona waktu yang tersimpan
     * di sesi (fallback zona kelompok).
     *
     * @param array<string, mixed> $session
     */
    private function sessionLocalDate(array $session, string $fallbackTimezone): string
    {
        $sessionTz = (string) ($session['timezone'] ?? '');
        $sessionTz = $sessionTz === '' ? $fallbackTimezone : $sessionTz;

        if (! empty($session['start_at'])) {
            return TimeService::localDate(TimeService::fromStorage((string) $session['start_at']), $sessionTz);
        }

        return (string) ($session['planned_date'] ?? '');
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

        $timezone = $this->groupTimezone($groupId);
        $today    = TimeService::today($timezone);

        foreach ($cycles as $cycle) {
            if ((string) $cycle['end_date'] >= $today) {
                return 'Sementara';
            }
        }

        // Kehadiran: semua sesi pada periode itu harus sudah closed atau
        // cancelled. Tanggal sesi memakai tanggal lokal start_at sehingga
        // konsisten dengan penyaringan sesi laporan.
        $scheduled = $this->db->table('mentoring_sessions')
            ->select('start_at, planned_date, timezone')
            ->where('group_id', $groupId)
            ->where('status', 'scheduled')
            ->get()
            ->getResultArray();

        foreach ($scheduled as $session) {
            $date = $this->sessionLocalDate($session, $timezone);

            if ($date >= $periodStart && $date <= $periodEnd) {
                return 'Sementara';
            }
        }

        return 'Final';
    }

    private function groupTimezone(int $groupId): string
    {
        $row = $this->db->table('groups')->select('timezone')->where('id', $groupId)->get()->getRowArray();

        return (string) ($row['timezone'] ?? config('Auth')->defaultTimezone);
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
