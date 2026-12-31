<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\GroupScope;
use App\Libraries\TimeService;
use App\Libraries\YaumiyahRules;
use CodeIgniter\Database\BaseConnection;

/**
 * Laporan yaumiyah untuk pembina (FR-RPT-01/02/06; BR-11, BR-18, BR-19).
 *
 * - Hanya periode Final yang boleh dilihat pembina.
 * - Saat periode Final, hasil tiap peserta disimpan sebagai snapshot dan
 *   dibekukan (BR-18). Perubahan pengaturan, zona waktu, atau keanggotaan
 *   tidak menghitung ulang snapshot. Koreksi data sesudahnya membuat versi
 *   snapshot baru berlabel "Final (dikoreksi)".
 * - Laki-laki: persentase tepat. Perempuan: persentase tepat hanya bila
 *   persetujuan exact_percentage aktif saat laporan ditampilkan/diekspor;
 *   selain itu kategori <50%, 50–79%, ≥80%.
 * - Ringkasan kelompok hanya jumlah orang per kategori, tanpa rata-rata.
 * - Tidak memuat tanggal halangan, jumlah hari, pembagi, atau nama admin.
 */
final class YaumiyahReportService
{
    private BaseConnection $db;
    private GroupScope $scope;
    private YaumiyahCalculator $calc;
    private ConsentService $consents;
    private AuditLogger $audit;

    public function __construct(
        ?BaseConnection $db = null,
        ?GroupScope $scope = null,
        ?YaumiyahCalculator $calc = null,
        ?ConsentService $consents = null,
        ?AuditLogger $audit = null
    ) {
        $this->db       = $db ?? db_connect();
        $this->scope    = $scope ?? new GroupScope($this->db);
        $this->calc     = $calc ?? new YaumiyahCalculator($this->db);
        $this->consents = $consents ?? new ConsentService($this->db);
        $this->audit    = $audit ?? new AuditLogger($this->db);
    }

    /**
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, report?: array<string, mixed>}
     */
    public function build(
        array $actor,
        int $groupId,
        string $periodType,
        string $periodStart,
        string $periodEnd
    ): array {
        // SEC-02: kelompok di luar cakupan -> 404.
        if (! $this->scope->canManageGroup($actor, $groupId)) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404, 'message' => 'Sumber daya tidak ditemukan.'];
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

        if (! YaumiyahRules::isDate($periodStart)) {
            $errors['period_start'] = ['period_start harus berformat YYYY-MM-DD.'];
        }

        if (! YaumiyahRules::isDate($periodEnd)) {
            $errors['period_end'] = ['period_end harus berformat YYYY-MM-DD.'];
        }

        if ($errors === [] && $periodStart > $periodEnd) {
            $errors['period_end'] = ['period_end harus sama dengan atau sesudah period_start.'];
        }

        if ($errors === [] && TimeService::diffDays($periodStart, $periodEnd) > 366) {
            $errors['period_end'] = ['Rentang periode maksimal 366 hari.'];
        }

        if ($errors !== []) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => $errors,
            ];
        }

        // BR-19: pembina hanya melihat periode Final.
        if ($this->calc->periodStatus($groupId, $periodStart, $periodEnd) !== 'Final') {
            return [
                'ok'      => false,
                'error'   => 'PERIOD_NOT_FINAL',
                'status'  => 409,
                'message' => 'Laporan yaumiyah hanya tersedia untuk periode Final.',
            ];
        }

        $participantIds = $this->participantIds($groupId, $periodStart, $periodEnd);

        $summary = [];

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $summary[$component] = array_fill_keys(YaumiyahRules::CATEGORIES, 0);
        }

        $rows       = [];
        $maxVersion = 0;

        // Operasi multi-baris (pembekuan snapshot seluruh peserta) dalam satu
        // transaksi (PRD Bab 9).
        $this->db->transBegin();

        try {
            foreach ($participantIds as $userId) {
                $snapshot   = $this->freeze($userId, $groupId, $periodType, $periodStart, $periodEnd);
                $payload    = $snapshot['payload'];
                $version    = $snapshot['version'];
                $maxVersion = max($maxVersion, $version);

                $rows[] = $this->presentRow($userId, $payload, $summary);
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        $report = [
            'group_id'     => $groupId,
            'group_name'   => $this->groupName($groupId),
            'period_type'  => $periodType,
            'period_start' => $periodStart,
            'period_end'   => $periodEnd,
            'status_label' => $maxVersion > 1 ? 'Final (dikoreksi)' : 'Final',
            'method'       => 'Persentase per komponen sesuai BR-05; laporan yaumiyah pembina hanya memuat periode Final.',
            'generated_at' => TimeService::toStorage(TimeService::now()),
            'participants' => count($rows),
            'rows'         => $rows,
            'summary'      => $summary,
        ];

        return ['ok' => true, 'report' => $report];
    }

    /**
     * Bekukan hasil seorang peserta. Idempoten selama data sumber sama.
     *
     * @return array{version: int, payload: array<string, mixed>, created: bool}
     */
    private function freeze(
        int $userId,
        int $groupId,
        string $periodType,
        string $periodStart,
        string $periodEnd
    ): array {
        $fresh      = $this->freshPayload($userId, $groupId, $periodStart, $periodEnd);
        $sourceHash = $fresh['source_hash'];

        $latest = $this->db->table('report_snapshots')
            ->where('group_id', $groupId)
            ->where('user_id', $userId)
            ->where('period_type', $periodType)
            ->where('period_start', $periodStart)
            ->where('period_end', $periodEnd)
            ->orderBy('version', 'DESC')
            ->get()
            ->getRowArray();

        if ($latest !== null) {
            $stored = $this->decodePayload($latest['payload']);

            if (($stored['source_hash'] ?? null) === $sourceHash) {
                // BR-18: snapshot beku; jangan dihitung ulang.
                return ['version' => (int) $latest['version'], 'payload' => $stored, 'created' => false];
            }

            // BR-20: penarikan persetujuan halangan menghapus periode halangan
            // secara permanen, tetapi snapshot Final tetap. Bila hanya data
            // halangan yang berubah (log, tilawah, target sama), pakai snapshot
            // yang tersimpan.
            if (isset($stored['data_hash'], $fresh['data_hash']) && $stored['data_hash'] === $fresh['data_hash']) {
                return ['version' => (int) $latest['version'], 'payload' => $stored, 'created' => false];
            }

            $maxRow = $this->db->table('report_snapshots')
                ->selectMax('version', 'max_version')
                ->where('group_id', $groupId)
                ->where('user_id', $userId)
                ->where('period_type', $periodType)
                ->where('period_start', $periodStart)
                ->get()
                ->getRowArray();

            $version = (int) ($maxRow['max_version'] ?? 0) + 1;
            $payload = $fresh;
            $payload['status_label'] = 'Final (dikoreksi)';
            $this->insertSnapshot($userId, $groupId, $periodType, $periodStart, $periodEnd, $version, $payload);

            return ['version' => $version, 'payload' => $payload, 'created' => true];
        }

        $version = 1;
        $payload = $fresh;
        $payload['status_label'] = 'Final';
        $this->insertSnapshot($userId, $groupId, $periodType, $periodStart, $periodEnd, $version, $payload);

        return ['version' => $version, 'payload' => $payload, 'created' => true];
    }

    /**
     * Pembekuan laporan harian (PRD Bab 7): bekukan semua periode yang sudah
     * Final untuk seluruh kelompok. Idempoten; aman dijalankan berulang.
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
            $bounds  = $this->db->table('cycles')
                ->selectMin('start_date', 'min_start')
                ->selectMax('end_date', 'max_end')
                ->where('group_id', $groupId)
                ->get()
                ->getRowArray();

            if ($bounds === null || $bounds['min_start'] === null || $bounds['max_end'] === null) {
                continue;
            }

            $cycles = $this->calc->cyclesForRange($groupId, (string) $bounds['min_start'], (string) $bounds['max_end']);
            $candidates = [];

            foreach ($cycles as $cycle) {
                $start = (string) $cycle['start_date'];
                $end   = (string) $cycle['end_date'];

                $monthCursor = substr($start, 0, 7) . '-01';
                $monthLast  = substr($end, 0, 7) . '-01';

                while ($monthCursor <= $monthLast) {
                    $monthEnd = (new \DateTimeImmutable($monthCursor))->format('Y-m-t');
                    $candidates['monthly|' . $monthCursor] = ['monthly', $monthCursor, $monthEnd];

                    $monthCursor = (new \DateTimeImmutable($monthCursor))
                        ->modify('first day of next month')
                        ->format('Y-m-d');
                }

                $year = substr($start, 0, 4);
                $lastYear = substr($end, 0, 4);

                while ($year <= $lastYear) {
                    $candidates['yearly|' . $year] = ['yearly', $year . '-01-01', $year . '-12-31'];
                    $year = (string) ((int) $year + 1);
                }

                $candidates['cycle|' . $start . '|' . $end] = ['cycle', $start, $end];
            }

            $due = [];

            foreach ($candidates as $candidate) {
                [$periodType, $start, $end] = $candidate;

                if ($this->calc->periodStatus($groupId, $start, $end) !== 'Final') {
                    continue;
                }

                $due[] = $candidate;
            }

            foreach ($due as $candidate) {
                [$periodType, $start, $end] = $candidate;
                $participantIds = $this->participantIds($groupId, $start, $end);
                $periods++;

                $this->db->transBegin();

                try {
                    foreach ($participantIds as $userId) {
                        $snapshot = $this->freeze($userId, $groupId, $periodType, $start, $end);

                        if ($snapshot['created']) {
                            $snapshots++;
                        }
                    }

                    $this->db->transCommit();
                } catch (\Throwable $e) {
                    $this->db->transRollback();

                    throw $e;
                }
            }
        }

        return ['periods' => $periods, 'snapshots' => $snapshots];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function insertSnapshot(
        int $userId,
        int $groupId,
        string $periodType,
        string $periodStart,
        string $periodEnd,
        int $version,
        array $payload
    ): void {
        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->table('report_snapshots')->insert([
            'group_id'     => $groupId,
            'user_id'      => $userId,
            'period_type'  => $periodType,
            'period_start' => $periodStart,
            'period_end'   => $periodEnd,
            'version'      => $version,
            'payload'      => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'finalized_at' => $stamp,
            'created_at'   => $stamp,
            'updated_at'   => $stamp,
        ]);

        $this->audit->log(null, AuditLogger::REPORT_SNAPSHOT_CREATED, 'report_snapshot', (int) $this->db->insertID(), [
            'period_type'  => $periodType,
            'period_start' => $periodStart,
            'version'      => $version,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function freshPayload(int $userId, int $groupId, string $periodStart, string $periodEnd): array
    {
        $user     = $this->calc->user($userId);
        $computed = $this->calc->compute($userId, $groupId, $periodStart, $periodEnd);

        $components = [];

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $components[$component] = [
                'achievement' => $computed['components'][$component]['achievement'],
            ];
        }

        return array_merge([
            'user_id'     => $userId,
            'name'        => (string) ($user['name'] ?? ''),
            'gender'      => $user['gender'] ?? null,
            'components'  => $components,
        ], $this->sourceHash($userId, $groupId, $periodStart, $periodEnd));
    }

    /**
     * Sidik data sumber yang menentukan angka laporan. Pengaturan, zona waktu,
     * dan keanggotaan sengaja tidak masuk agar snapshot tidak dihitung ulang
     * oleh perubahannya (BR-18). data_hash memisahkan data yang boleh
     * dikoreksi (log, tilawah, target) dari data halangan (BR-20).
     *
     * @return array{data_hash: string, halangan_hash: string, source_hash: string}
     */
    private function sourceHash(int $userId, int $groupId, string $periodStart, string $periodEnd): array
    {
        $logs = $this->db->table('yaumiyah_daily_logs')
            ->where('user_id', $userId)
            ->where('group_id_snapshot', $groupId)
            ->where('log_date >=', $periodStart)
            ->where('log_date <=', $periodEnd)
            ->orderBy('log_date', 'ASC')
            ->get()
            ->getResultArray();

        $normalizedLogs = [];

        foreach ($logs as $log) {
            $normalizedLogs[] = [
                'log_date'    => (string) $log['log_date'],
                'jamaah'      => $log['jamaah'],
                'qiyam'       => $log['qiyam'],
                'dhuha'       => $log['dhuha'],
                'rawatib'     => $log['rawatib'],
                'matsurat_am' => $log['matsurat_am'],
                'matsurat_pm' => $log['matsurat_pm'],
                'fasting'     => $log['fasting'],
            ];
        }

        $tilawah = $this->db->table('tilawah_entries')
            ->select('id, log_date, pages, source, deleted_at')
            ->where('user_id', $userId)
            ->where('group_id_snapshot', $groupId)
            ->where('log_date >=', $periodStart)
            ->where('log_date <=', $periodEnd)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $halangan = $this->db->table('halangan_periods')
            ->select('id, start_date, end_date, deleted_at')
            ->where('user_id', $userId)
            ->where('start_date <=', $periodEnd)
            ->groupStart()
                ->where('end_date', null)
                ->orWhere('end_date >=', $periodStart)
            ->groupEnd()
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $targets = $this->db->table('yaumiyah_targets')
            ->select('id, component, value, effective_cycle_start')
            ->where('user_id', $userId)
            ->where('effective_cycle_start <=', $periodEnd)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $dataHash = hash('sha256', (string) json_encode([
            'period_start' => $periodStart,
            'period_end'   => $periodEnd,
            'logs'         => $normalizedLogs,
            'tilawah'      => $tilawah,
            'targets'      => $targets,
        ], JSON_UNESCAPED_UNICODE));

        $halanganHash = hash('sha256', (string) json_encode($halangan, JSON_UNESCAPED_UNICODE));

        return [
            'data_hash'     => $dataHash,
            'halangan_hash' => $halanganHash,
            'source_hash'   => hash('sha256', $dataHash . '|' . $halanganHash),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function decodePayload(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        $decoded = json_decode((string) $payload, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, array<string, int>> $summary
     *
     * @return array<string, mixed>
     */
    private function presentRow(int $userId, array $payload, array &$summary): array
    {
        $user = $this->calc->user($userId);
        $name = ($user !== null && $user['anonymized_at'] !== null)
            ? 'Peserta'
            : (string) ($payload['name'] ?? '');

        $gender = $payload['gender'] ?? null;

        $exactAllowed = $gender === 'L'
            || ($gender === 'P' && $this->consents->isGranted($userId, 'exact_percentage'));

        $components = [];

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $raw = $payload['components'][$component]['achievement'] ?? null;
            $achievement = $raw === null ? null : (float) $raw;
            $category    = YaumiyahRules::categoryFor($achievement);

            if (isset($summary[$component][$category])) {
                $summary[$component][$category]++;
            }

            if ($exactAllowed) {
                $components[$component] = [
                    'label'    => YaumiyahRules::formatExact($achievement),
                    'category' => $category,
                    'exact'    => $achievement === null
                        ? null
                        : round(min(100.0, max(0.0, $achievement)), 2),
                ];
            } else {
                $components[$component] = [
                    'label'    => $achievement === null ? '—' : $category,
                    'category' => $category,
                ];
            }
        }

        return [
            'user_id'    => $userId,
            'name'       => $name,
            'components' => $components,
        ];
    }

    /**
     * Peserta yang pernah aktif di kelompok pada rentang periode.
     *
     * @return list<int>
     */
    private function participantIds(int $groupId, string $periodStart, string $periodEnd): array
    {
        $rows = $this->db->table('group_memberships')
            ->select('user_id')
            ->where('group_id', $groupId)
            ->where('joined_date <=', $periodEnd)
            ->groupStart()
                ->where('left_date', null)
                ->orWhere('left_date >=', $periodStart)
            ->groupEnd()
            ->orderBy('user_id', 'ASC')
            ->get()
            ->getResultArray();

        $ids = [];

        foreach ($rows as $row) {
            $ids[(int) $row['user_id']] = true;
        }

        return array_keys($ids);
    }

    private function groupName(int $groupId): string
    {
        $row = $this->db->table('groups')->select('name')->where('id', $groupId)->get()->getRowArray();

        return (string) ($row['name'] ?? '');
    }
}
