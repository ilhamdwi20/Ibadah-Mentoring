<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\CycleService;
use App\Libraries\GroupScope;
use App\Libraries\SessionPhase;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Mentoring sessions (FR-MNT-01, 10, 14; BR-03, BR-08, BR-17).
 *
 * Status tersimpan hanya scheduled, cancelled, closed. Fase sesi diturunkan
 * dari waktu server lewat SessionPhase, tidak pernah disimpan.
 */
final class SessionService
{
    private BaseConnection $db;
    private GroupScope $scope;
    private AuditLogger $audit;
    private CycleService $cycles;

    public function __construct(
        ?BaseConnection $db = null,
        ?GroupScope $scope = null,
        ?AuditLogger $audit = null,
        ?CycleService $cycles = null
    ) {
        $this->db     = $db ?? db_connect();
        $this->scope  = $scope ?? new GroupScope($this->db);
        $this->audit  = $audit ?? new AuditLogger($this->db);
        $this->cycles = $cycles ?? new CycleService($this->db);
    }

    /**
     * FR-MNT-01: buat sesi.
     *
     * Sistem mengisi grace_end_at dan siklus (BR-03, BR-08). end_at <= start_at
     * ditolak. Waktu yang dikirim klien adalah waktu lokal zona kelompok dan
     * disimpan sebagai UTC (BR-01).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, session?: array<string, mixed>}
     */
    public function create(array $actor, array $input): array
    {
        $errors = [];

        $groupId = (int) ($input['group_id'] ?? 0);

        if ($groupId <= 0) {
            $errors['group_id'] = ['group_id wajib diisi.'];
        }

        $title = trim((string) ($input['title'] ?? ''));

        if ($title === '') {
            $errors['title'] = ['Judul wajib diisi.'];
        } elseif (mb_strlen($title) > 200) {
            $errors['title'] = ['Judul maksimal 200 karakter.'];
        }

        $plannedDate = (string) ($input['planned_date'] ?? '');
        $startLocal  = (string) ($input['start_at'] ?? '');
        $endLocal    = (string) ($input['end_at'] ?? '');

        // FR-MNT-07: pemateri dan notulensi teks biasa.
        $speaker = isset($input['speaker']) ? trim((string) $input['speaker']) : null;

        if ($speaker !== null && mb_strlen($speaker) > 150) {
            $errors['speaker'] = ['Pemateri maksimal 150 karakter.'];
        }

        $notes = isset($input['notes']) ? (string) $input['notes'] : null;

        if ($notes !== null && mb_strlen($notes) > 20000) {
            $errors['notes'] = ['Notulensi maksimal 20000 karakter.'];
        }

        if (! $this->isDate($plannedDate)) {
            $errors['planned_date'] = ['Tanggal rencana harus berformat YYYY-MM-DD.'];
        }

        if (! $this->isDateTime($startLocal)) {
            $errors['start_at'] = ['Waktu mulai harus berformat YYYY-MM-DD HH:MM.'];
        }

        if (! $this->isDateTime($endLocal)) {
            $errors['end_at'] = ['Waktu selesai harus berformat YYYY-MM-DD HH:MM.'];
        }

        if ($errors === []) {
            $startUtc = $this->localToUtc($startLocal, $this->groupTimezone($groupId));
            $endUtc   = $this->localToUtc($endLocal, $this->groupTimezone($groupId));

            if ($endUtc <= $startUtc) {
                $errors['end_at'] = ['Waktu selesai harus sesudah waktu mulai.'];
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        // FR-AUTH-09 / SEC-02: kelompok di luar cakupan dibalas 404.
        if (! $this->scope->canManageGroup($actor, $groupId)) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $timezone = $this->groupTimezone($groupId);
        $startUtc = $this->localToUtc($startLocal, $timezone);
        $endUtc   = $this->localToUtc($endLocal, $timezone);

        $now   = TimeService::now();
        $stamp = TimeService::toStorage($now);

        // Sesi terikat pada siklus yang memuat tanggal rencana awalnya (BR-03).
        $cycle = $this->cycles->ensureCycleForDate($groupId, $plannedDate, $stamp);

        $this->db->transBegin();

        try {
            $this->db->table('mentoring_sessions')->insert([
                'group_id'    => $groupId,
                'cycle_id'    => $cycle['id'],
                'title'       => $title,
                'planned_date' => $plannedDate,
                'start_at'    => $startUtc,
                'end_at'      => $endUtc,
                'grace_end_at' => SessionPhase::graceEndFor($endUtc),
                'timezone'    => $timezone,
                'status'      => 'scheduled',
                // SEC-08: 32 byte acak per sesi, tidak pernah dikirim ke klien.
                'qr_secret'   => random_bytes(32),
                'speaker'     => $speaker === '' ? null : $speaker,
                'notes'       => $notes,
                'created_at'  => $stamp,
                'updated_at'  => $stamp,
            ]);

            $sessionId = (int) $this->db->insertID();

            $this->audit->log(
                (int) $actor['id'],
                AuditLogger::SESSION_CREATED,
                'mentoring_session',
                (string) $sessionId,
                ['group_id' => $groupId]
            );

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        $session = $this->find($sessionId);

        // present(), bukan baris mentah: qr_secret (VARBINARY) tidak boleh
        // ikut ke klien (SEC-08) dan byte acaknya tidak valid sebagai UTF-8
        // sehingga json_encode gagal.
        return ['ok' => true, 'session' => $this->present($session)];
    }

    /**
     * FR-MNT-10: ubah jadwal sebelum sesi closed.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, session?: array<string, mixed>}
     */
    public function update(array $actor, int $sessionId, array $input): array
    {
        $session = $this->findManageable($actor, $sessionId);

        if ($session === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($session['status'] !== 'scheduled') {
            return ['ok' => false, 'error' => 'SESSION_CLOSED', 'status' => 409];
        }

        $timezone = (string) $session['timezone'];
        $errors   = [];
        $updates  = [];

        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);

            if ($title === '' || mb_strlen($title) > 200) {
                $errors['title'] = ['Judul wajib diisi, maksimal 200 karakter.'];
            } else {
                $updates['title'] = $title;
            }
        }

        // FR-MNT-07: pemateri dan notulensi.
        if (array_key_exists('speaker', $input)) {
            $speaker = trim((string) $input['speaker']);

            if (mb_strlen($speaker) > 150) {
                $errors['speaker'] = ['Pemateri maksimal 150 karakter.'];
            } else {
                $updates['speaker'] = $speaker === '' ? null : $speaker;
            }
        }

        if (array_key_exists('notes', $input)) {
            $notes = (string) $input['notes'];

            if (mb_strlen($notes) > 20000) {
                $errors['notes'] = ['Notulensi maksimal 20000 karakter.'];
            } else {
                $updates['notes'] = $notes === '' ? null : $notes;
            }
        }

        if (array_key_exists('planned_date', $input)) {
            if (! $this->isDate((string) $input['planned_date'])) {
                $errors['planned_date'] = ['Tanggal rencana harus berformat YYYY-MM-DD.'];
            } else {
                $updates['planned_date'] = (string) $input['planned_date'];
            }
        }

        $startLocal = array_key_exists('start_at', $input) ? (string) $input['start_at'] : null;
        $endLocal   = array_key_exists('end_at', $input) ? (string) $input['end_at'] : null;

        if ($startLocal !== null && ! $this->isDateTime($startLocal)) {
            $errors['start_at'] = ['Waktu mulai harus berformat YYYY-MM-DD HH:MM.'];
        }

        if ($endLocal !== null && ! $this->isDateTime($endLocal)) {
            $errors['end_at'] = ['Waktu selesai harus berformat YYYY-MM-DD HH:MM.'];
        }

        if ($errors === []) {
            $startUtc = $startLocal !== null
                ? $this->localToUtc($startLocal, $timezone)
                : (string) $session['start_at'];
            $endUtc = $endLocal !== null
                ? $this->localToUtc($endLocal, $timezone)
                : (string) $session['end_at'];

            if ($endUtc <= $startUtc) {
                $errors['end_at'] = ['Waktu selesai harus sesudah waktu mulai.'];
            }

            if ($startLocal !== null) {
                $updates['start_at'] = $startUtc;
            }

            if ($endLocal !== null) {
                $updates['end_at']      = $endUtc;
                $updates['grace_end_at'] = SessionPhase::graceEndFor($endUtc);
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        // BR-03: jadwal ulang tidak memindahkan sesi ke siklus lain.
        $updates['updated_at'] = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $this->db->table('mentoring_sessions')->where('id', $sessionId)->update($updates);

            $this->audit->log(
                (int) $actor['id'],
                AuditLogger::SESSION_UPDATED,
                'mentoring_session',
                (string) $sessionId,
                ['changed' => array_keys($updates)]
            );

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return ['ok' => true, 'session' => $this->present($this->find($sessionId))];
    }

    /**
     * FR-MNT-10: batalkan sesi, termasuk yang sudah closed, dengan alasan.
     *
     * Sesi batal tidak menghasilkan Alpa dan keluar dari pembagi (BR-10).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, session?: array<string, mixed>}
     */
    public function cancel(array $actor, int $sessionId, string $reason): array
    {
        $session = $this->findManageable($actor, $sessionId);

        if ($session === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $reason = trim($reason);

        if ($reason === '') {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['reason' => ['Alasan pembatalan wajib diisi.']],
            ];
        }

        if (mb_strlen($reason) > 255) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['reason' => ['Alasan pembatalan maksimal 255 karakter.']],
            ];
        }

        if ($session['status'] === 'cancelled') {
            return ['ok' => false, 'error' => 'ALREADY_CANCELLED', 'status' => 409];
        }

        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $this->db->table('mentoring_sessions')
                ->where('id', $sessionId)
                ->update([
                    'status'        => 'cancelled',
                    'cancel_reason' => $reason,
                    'cancelled_at'  => $stamp,
                    'updated_at'    => $stamp,
                ]);

            $this->audit->log(
                (int) $actor['id'],
                AuditLogger::SESSION_CANCELLED,
                'mentoring_session',
                (string) $sessionId,
                ['reason' => $reason]
            );

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return ['ok' => true, 'session' => $this->present($this->find($sessionId))];
    }

    /**
     * Sesi yang boleh dikelola aktor, atau null (SEC-02: 404, bukan 403).
     *
     * @param array<string, mixed> $actor
     *
     * @return array<string, mixed>|null
     */
    public function findManageable(array $actor, int $sessionId): ?array
    {
        $session = $this->find($sessionId);

        if ($session === null) {
            return null;
        }

        if (! $this->scope->canManageGroup($actor, (int) $session['group_id'])) {
            return null;
        }

        return $session;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $sessionId): ?array
    {
        $row = $this->db->table('mentoring_sessions')->where('id', $sessionId)->get()->getRowArray();

        return $row === null ? null : $row;
    }

    /**
     * Sesi yang berhak dilihat seorang peserta: sesi pada kelompok tempat ia
     * menjadi peserta aktif pada tanggal rencana sesi (BR-02).
     *
     * Di luar itu null -> controller membalas 404 (SEC-02).
     *
     * @return array<string, mixed>|null
     */
    public function findForParticipant(int $userId, int $sessionId): ?array
    {
        $session = $this->find($sessionId);

        if ($session === null) {
            return null;
        }

        if (! $this->isParticipantAt($userId, (int) $session['group_id'], (string) $session['planned_date'])) {
            return null;
        }

        return $session;
    }

    /**
     * Sesi pada kelompok tempat peserta aktif, urut terbaru lebih dulu.
     *
     * @return list<array<string, mixed>>
     */
    public function listForParticipant(int $userId): array
    {
        $today = TimeService::today((string) config('Auth')->defaultTimezone);

        $memberships = $this->db->table('group_memberships')
            ->select('group_id, joined_date, left_date')
            ->where('user_id', $userId)
            ->get()
            ->getResultArray();

        if ($memberships === []) {
            return [];
        }

        $rows = $this->db->table('mentoring_sessions')
            ->whereIn('group_id', array_map(static fn (array $m): int => (int) $m['group_id'], $memberships))
            ->orderBy('start_at', 'DESC')
            ->get()
            ->getResultArray();

        $visible = [];

        foreach ($rows as $row) {
            foreach ($memberships as $m) {
                if ((int) $m['group_id'] !== (int) $row['group_id']) {
                    continue;
                }

                $joined = (string) $m['joined_date'];
                $left   = $m['left_date'];
                $date   = (string) $row['planned_date'];

                $activeOnDate = $joined <= $date && ($left === null || (string) $left >= $date);

                if ($activeOnDate) {
                    $visible[] = $row;

                    continue 2;
                }

                // Sesi mendatang di kelompok yang sama tetap boleh dilihat
                // selama keanggotaan belum ditutup.
                if ($left === null && $date >= $today) {
                    $visible[] = $row;

                    continue 2;
                }
            }
        }

        return $visible;
    }

    /**
     * Apakah user adalah peserta kelompok pada tanggal d (BR-02).
     */
    private function isParticipantAt(int $userId, int $groupId, string $date): bool
    {
        $row = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('group_id', $groupId)
            ->where('joined_date <=', $date)
            ->groupStart()
                ->where('left_date', null)
                ->orWhere('left_date >=', $date)
            ->groupEnd()
            ->get()
            ->getRowArray();

        return $row !== null;
    }

    /**
     * Daftar sesi dalam cakupan kelompok aktor, dengan fase terhitung.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $filters
     *
     * @return list<array<string, mixed>>
     */
    public function listForActor(array $actor, array $filters = []): array
    {
        $groupIds = $this->scope->manageableGroupIds($actor);

        if ($groupIds === []) {
            return [];
        }

        $builder = $this->db->table('mentoring_sessions')
            ->whereIn('group_id', $groupIds);

        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];

            // Filter di luar cakupan menghasilkan daftar kosong, bukan 403.
            if (! in_array($groupId, $groupIds, true)) {
                return [];
            }

            $builder->where('group_id', $groupId);
        }

        if (! empty($filters['status'])) {
            $builder->where('status', (string) $filters['status']);
        }

        $rows = $builder->orderBy('start_at', 'DESC')->get()->getResultArray();

        return array_map(fn (array $row): array => $this->present($row), $rows);
    }

    /**
     * Bentuk sesi untuk API. qr_secret tidak pernah ikut (SEC-08).
     *
     * @param array<string, mixed> $session
     *
     * @return array<string, mixed>
     */
    public function present(array $session): array
    {
        $now = TimeService::now();

        return [
            'id'           => (int) $session['id'],
            'group_id'     => (int) $session['group_id'],
            'cycle_id'     => $session['cycle_id'] === null ? null : (int) $session['cycle_id'],
            'title'        => $session['title'],
            'planned_date' => $session['planned_date'],
            'start_at'     => $this->toLocal((string) $session['start_at'], (string) $session['timezone']),
            'end_at'       => $this->toLocal((string) $session['end_at'], (string) $session['timezone']),
            'grace_end_at' => $this->toLocal((string) $session['grace_end_at'], (string) $session['timezone']),
            'timezone'     => $session['timezone'],
            'status'       => $session['status'],
            'phase'        => SessionPhase::of($session, $now),
            'cancel_reason' => $session['cancel_reason'],
            'cancelled_at' => $session['cancelled_at'],
            'finalized_at' => $session['finalized_at'],
            'speaker'      => $session['speaker'],
            'notes'        => $session['notes'],
            'headcount'    => $session['headcount'] === null ? null : (int) $session['headcount'],
            'created_at'   => $session['created_at'],
            'updated_at'   => $session['updated_at'],
        ];
    }

    /**
     * Waktu lokal zona kelompok -> UTC untuk disimpan. BR-01.
     */
    private function localToUtc(string $local, string $timezone): string
    {
        $moment = new \DateTimeImmutable($local, new \DateTimeZone($timezone));

        return TimeService::toStorage($moment);
    }

    /**
     * UTC -> waktu lokal zona kelompok untuk ditampilkan.
     */
    private function toLocal(string $utc, string $timezone): string
    {
        return TimeService::fromStorage($utc)
            ->setTimezone(new \DateTimeZone($timezone))
            ->format('Y-m-d H:i:s');
    }

    private function groupTimezone(int $groupId): string
    {
        $row = $this->db->table('groups')->select('timezone')->where('id', $groupId)->get()->getRowArray();

        return (string) ($row['timezone'] ?? config('Auth')->defaultTimezone);
    }

    private function isDate(string $value): bool
    {
        return $value !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    /**
     * Tanggal dan jam harus benar-benar ada (bukan 2026-02-30 atau 25:99)
     * supaya DateTimeImmutable tidak melempar exception atau menggeser hari.
     */
    private function isDateTime(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m) !== 1) {
            return false;
        }

        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }

        if ((int) $m[4] > 23 || (int) $m[5] > 59) {
            return false;
        }

        return ($m[6] ?? '') === '' || (int) $m[6] <= 59;
    }
}
