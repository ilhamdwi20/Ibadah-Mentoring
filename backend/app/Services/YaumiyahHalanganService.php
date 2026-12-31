<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\TimeService;
use App\Libraries\YaumiyahRules;
use CodeIgniter\Database\BaseConnection;

/**
 * Periode halangan peserta perempuan (FR-YMY-05, FR-YMY-07; BR-04, BR-06,
 * BR-20).
 *
 * - Hanya untuk peserta gender P dengan persetujuan halangan aktif.
 * - Tanggal yang ditambah atau dihapus harus di antara batas awal (yang lebih
 *   dulu dari awal siklus berjalan dan kemarin) dan hari ini.
 * - Tanggal mulai yang tidak diubah tidak terkena batas.
 * - Periode boleh terbuka (end_date null) dan tidak boleh tumpang tindih.
 * - Penghapusan soft delete; penarikan persetujuan (BR-20) menghapus permanen
 *   lewat ConsentService.
 */
final class YaumiyahHalanganService
{
    private YaumiyahCalculator $calc;
    private BaseConnection $db;
    private AuditLogger $audit;

    public function __construct(
        ?BaseConnection $db = null,
        ?YaumiyahCalculator $calc = null,
        ?AuditLogger $audit = null
    ) {
        $this->db   = $db ?? db_connect();
        $this->calc = $calc ?? new YaumiyahCalculator($this->db);
        $this->audit = $audit ?? new AuditLogger($this->db);
    }

    /**
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, data?: list<array<string, mixed>>, meta?: array<string, mixed>}
     */
    public function list(array $actor): array
    {
        $guard = $this->guard($actor);

        if ($guard !== null) {
            return $guard;
        }

        $userId = (int) $actor['id'];

        $rows = $this->db->table('halangan_periods')
            ->where('user_id', $userId)
            ->where('deleted_at IS NULL', null, false)
            ->orderBy('start_date', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return [
            'ok'   => true,
            'data' => array_map(fn (array $row): array => $this->present($row), $rows),
            'meta' => ['total' => count($rows)],
        ];
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function create(array $actor, array $payload): array
    {
        $guard = $this->guard($actor);

        if ($guard !== null) {
            return $guard;
        }

        $context = $this->calc->currentContext((int) $actor['id']);

        if ($context === null) {
            return $this->notParticipant();
        }

        $errors = [];

        foreach (array_keys($payload) as $key) {
            if (! in_array((string) $key, ['start_date', 'end_date'], true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        $rawStart = $payload['start_date'] ?? null;
        $start    = is_string($rawStart) ? $rawStart : '';

        if (! YaumiyahRules::isDate($start)) {
            $errors['start_date'] = ['start_date harus berformat YYYY-MM-DD.'];
        }

        $end    = null;
        $hasEnd = array_key_exists('end_date', $payload) && $payload['end_date'] !== null && $payload['end_date'] !== '';

        if ($hasEnd) {
            $rawEnd = $payload['end_date'];

            if (! is_string($rawEnd) || ! YaumiyahRules::isDate($rawEnd)) {
                $errors['end_date'] = ['end_date harus berformat YYYY-MM-DD atau kosong.'];
            } else {
                $end = $rawEnd;
            }
        }

        if ($errors === [] && $end !== null && $end < $start) {
            $errors['end_date'] = ['end_date harus sama dengan atau sesudah start_date.'];
        }

        if ($errors !== []) {
            return $this->validation($errors);
        }

        $today = (string) $context['today'];

        if ($start > $today) {
            return $this->futureDate('start_date');
        }

        if ($end !== null && $end > $today) {
            return $this->futureDate('end_date');
        }

        $lowerBound = $this->lowerBound($context);

        if ($start < $lowerBound) {
            return $this->locked('start_date');
        }

        if ($this->overlaps((int) $actor['id'], $start, $end, null)) {
            return $this->overlap();
        }

        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->table('halangan_periods')->insert([
            'user_id'    => (int) $actor['id'],
            'start_date' => $start,
            'end_date'   => $end,
            'deleted_at' => null,
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ]);

        $id  = (int) $this->db->insertID();
        $row = $this->find($id, (int) $actor['id']);

        // SEC-12: tanggal halangan tidak pernah ditulis ke audit_logs.
        $this->audit->log((int) $actor['id'], AuditLogger::HALANGAN_PERIOD_CREATED, 'halangan_period', $id);

        return ['ok' => true, 'data' => $this->present($row)];
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function update(array $actor, int $id, array $payload): array
    {
        $guard = $this->guard($actor);

        if ($guard !== null) {
            return $guard;
        }

        $context = $this->calc->currentContext((int) $actor['id']);

        if ($context === null) {
            return $this->notParticipant();
        }

        $userId = (int) $actor['id'];
        $row    = $this->find($id, $userId);

        if ($row === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404, 'message' => 'Sumber daya tidak ditemukan.'];
        }

        if ($payload === []) {
            return $this->validation(['start_date' => ['Minimal satu field diisi.']]);
        }

        $errors = [];

        foreach (array_keys($payload) as $key) {
            if (! in_array((string) $key, ['start_date', 'end_date'], true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        $oldStart = (string) $row['start_date'];
        $oldEnd   = $row['end_date'] === null ? null : (string) $row['end_date'];

        $start = $oldStart;

        if (array_key_exists('start_date', $payload)) {
            $raw = $payload['start_date'];
            $start = is_string($raw) ? $raw : '';

            if (! YaumiyahRules::isDate($start)) {
                $errors['start_date'] = ['start_date harus berformat YYYY-MM-DD.'];
            }
        }

        $end    = $oldEnd;
        $hasEnd = array_key_exists('end_date', $payload);

        if ($hasEnd) {
            $raw = $payload['end_date'];
            $end = null;

            if ($raw !== null && $raw !== '') {
                if (! is_string($raw) || ! YaumiyahRules::isDate($raw)) {
                    $errors['end_date'] = ['end_date harus berformat YYYY-MM-DD atau kosong.'];
                } else {
                    $end = $raw;
                }
            }
        }

        if ($errors === [] && $end !== null && $end < $start) {
            $errors['end_date'] = ['end_date harus sama dengan atau sesudah start_date.'];
        }

        if ($errors !== []) {
            return $this->validation($errors);
        }

        $today = (string) $context['today'];

        if ($start > $today) {
            return $this->futureDate('start_date');
        }

        if ($end !== null && $end > $today) {
            return $this->futureDate('end_date');
        }

        $lowerBound = $this->lowerBound($context);

        $oldRange = $this->dateSet($oldStart, $oldEnd ?? $today, $today);
        $newRange = $this->dateSet($start, $end ?? $today, $today);
        $added    = array_diff_key($newRange, $oldRange);
        $removed  = array_diff_key($oldRange, $newRange);

        foreach ([$added, $removed] as $changed) {
            foreach (array_keys($changed) as $date) {
                if ($date < $lowerBound) {
                    return $this->locked($date === $start ? 'start_date' : 'end_date');
                }
            }
        }

        if ($this->overlaps($userId, $start, $end, $id)) {
            return $this->overlap();
        }

        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->table('halangan_periods')
            ->where('id', $id)
            ->where('user_id', $userId)
            ->update([
                'start_date' => $start,
                'end_date'   => $end,
                'updated_at' => $stamp,
            ]);

        $fresh = $this->find($id, $userId);
        $this->audit->log($userId, AuditLogger::HALANGAN_PERIOD_UPDATED, 'halangan_period', $id);

        return ['ok' => true, 'data' => $this->present($fresh)];
    }

    /**
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function delete(array $actor, int $id): array
    {
        $guard = $this->guard($actor);

        if ($guard !== null) {
            return $guard;
        }

        $context = $this->calc->currentContext((int) $actor['id']);

        if ($context === null) {
            return $this->notParticipant();
        }

        $userId = (int) $actor['id'];
        $row    = $this->find($id, $userId);

        if ($row === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404, 'message' => 'Sumber daya tidak ditemukan.'];
        }

        $today      = (string) $context['today'];
        $lowerBound = $this->lowerBound($context);
        $start      = (string) $row['start_date'];
        $end        = $row['end_date'] === null ? $today : min($today, (string) $row['end_date']);

        if ($start < $lowerBound || $end < $lowerBound) {
            return $this->locked('start_date');
        }

        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->table('halangan_periods')
            ->where('id', $id)
            ->where('user_id', $userId)
            ->update(['deleted_at' => $stamp, 'updated_at' => $stamp]);

        $this->audit->log($userId, AuditLogger::HALANGAN_PERIOD_DELETED, 'halangan_period', $id);

        return [
            'ok'   => true,
            'data' => [
                'id'       => $id,
                'deleted'  => true,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $actor
     *
     * @return array{ok: false, error: string, status: int, message: string}|null
     */
    private function guard(array $actor): ?array
    {
        if (($actor['role'] ?? '') !== 'user') {
            return [
                'ok'      => false,
                'error'   => 'FORBIDDEN',
                'status'  => 403,
                'message' => 'Endpoint ini hanya untuk peserta.',
            ];
        }

        if (($actor['gender'] ?? null) !== 'P') {
            return [
                'ok'      => false,
                'error'   => 'FORBIDDEN',
                'status'  => 403,
                'message' => 'Fitur halangan hanya untuk peserta perempuan.',
            ];
        }

        if (! (new ConsentService($this->db))->isGranted((int) $actor['id'], 'halangan')) {
            return [
                'ok'      => false,
                'error'   => 'HALANGAN_CONSENT_REQUIRED',
                'status'  => 403,
                'message' => 'Persetujuan halangan belum diberikan.',
            ];
        }

        return null;
    }

    /**
     * @param array{cycle: array<string, mixed>, today: string} $context
     */
    private function lowerBound(array $context): string
    {
        $yesterday = TimeService::addDays((string) $context['today'], -1);

        return min((string) $context['cycle']['start_date'], $yesterday);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(int $id, int $userId): ?array
    {
        return $this->db->table('halangan_periods')
            ->where('id', $id)
            ->where('user_id', $userId)
            ->where('deleted_at IS NULL', null, false)
            ->get()
            ->getRowArray();
    }

    private function overlaps(int $userId, string $start, ?string $end, ?int $excludeId): bool
    {
        $builder = $this->db->table('halangan_periods')
            ->where('user_id', $userId)
            ->where('deleted_at IS NULL', null, false)
            ->where('start_date <=', $end ?? '9999-12-31')
            ->groupStart()
                ->where('end_date', null)
                ->orWhere('end_date >=', $start)
            ->groupEnd();

        if ($excludeId !== null) {
            $builder->where('id !=', $excludeId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * @return array<string, true>
     */
    private function dateSet(string $start, string $end, string $today): array
    {
        if ($end > $today) {
            $end = $today;
        }

        $dates = [];

        if ($start > $end) {
            return $dates;
        }

        for ($d = $start; $d <= $end; $d = TimeService::addDays($d, 1)) {
            $dates[$d] = true;
        }

        return $dates;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'start_date' => (string) $row['start_date'],
            'end_date'   => $row['end_date'] === null ? null : (string) $row['end_date'],
            'is_open'    => $row['end_date'] === null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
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

    /**
     * @return array{ok: false, error: string, status: int, message: string, fields: array<string, list<string>>}
     */
    private function futureDate(string $field): array
    {
        return [
            'ok'      => false,
            'error'   => 'FUTURE_DATE',
            'status'  => 422,
            'message' => 'Tanggal di masa depan tidak dapat diisi.',
            'fields'  => [$field => ['Tanggal belum berjalan.']],
        ];
    }

    /**
     * @return array{ok: false, error: string, status: int, message: string, fields: array<string, list<string>>}
     */
    private function locked(string $field): array
    {
        return [
            'ok'      => false,
            'error'   => 'HALANGAN_LOCKED',
            'status'  => 403,
            'message' => 'Tanggal halangan sudah di luar batas koreksi.',
            'fields'  => [$field => ['Tanggal berada di luar batas awal yang diizinkan.']],
        ];
    }

    /**
     * @return array{ok: false, error: string, status: int, message: string, fields: array<string, list<string>>}
     */
    private function overlap(): array
    {
        return [
            'ok'      => false,
            'error'   => 'HALANGAN_OVERLAP',
            'status'  => 422,
            'message' => 'Periode halangan tumpang tindih dengan periode lain.',
            'fields'  => [
                'start_date' => ['Periode tumpang tindih dengan periode halangan yang sudah ada.'],
                'end_date'   => ['Periode tumpang tindih dengan periode halangan yang sudah ada.'],
            ],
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
            'message' => 'Data halangan tidak valid.',
            'fields'  => $fields,
        ];
    }
}
