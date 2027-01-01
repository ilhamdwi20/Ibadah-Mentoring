<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Libraries\ApiResponse;
use App\Libraries\AuditLogger;
use App\Libraries\GroupScope;
use App\Libraries\TimeService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * /api/v1/admin/groups (FR-AUTH-09).
 *
 * Creating and editing groups, memberships and mentor assignments is a super
 * admin operation (PRD Bab 3). A mentor only reads their own groups through
 * GET /admin/my-groups.
 */
class GroupsController extends BaseApiController
{
    /**
     * GET /api/v1/admin/groups
     */
    public function index(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $ids = (new GroupScope())->manageableGroupIds($actor);

        if ($ids === []) {
            return $this->ok([], ApiResponse::paginationMeta(1, 20, 0));
        }

        $rows = db_connect()->table('groups')
            ->whereIn('id', $ids)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return $this->ok(array_map([self::class, 'present'], $rows));
    }

    /**
     * GET /api/v1/admin/my-groups (any authenticated mentor)
     */
    public function myGroups(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $ids = (new GroupScope())->manageableGroupIds($actor);

        // FR-AUTH-09: an unassigned mentor gets an empty list, not an error.
        if ($ids === []) {
            return $this->ok([]);
        }

        $rows = db_connect()->table('groups')
            ->whereIn('id', $ids)
            ->orderBy('name', 'ASC')
            ->get()
            ->getResultArray();

        return $this->ok(array_map([self::class, 'present'], $rows));
    }

    /**
     * POST /api/v1/admin/groups (super admin)
     */
    public function create(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        if (($actor['role'] ?? '') !== 'super_admin') {
            return $this->fail('FORBIDDEN', 'Hanya super admin yang dapat membuat kelompok.', 403);
        }

        $payload = $this->payload();

        $name      = trim((string) ($payload['name'] ?? ''));
        $timezone  = (string) ($payload['timezone'] ?? config('Auth')->defaultTimezone);
        $weekday   = (int) ($payload['mentoring_weekday'] ?? 1);

        $errors = [];

        if ($name === '') {
            $errors['name'] = ['Nama kelompok wajib diisi.'];
        } elseif (mb_strlen($name) > 150) {
            $errors['name'] = ['Nama kelompok maksimal 150 karakter.'];
        }

        if (! TimeService::isAllowedTimezone($timezone)) {
            $errors['timezone'] = ['Zona waktu harus Asia/Jakarta, Asia/Makassar, atau Asia/Jayapura.'];
        }

        if ($weekday < 1 || $weekday > 7) {
            $errors['mentoring_weekday'] = ['Hari mentoring harus 1-7 (Senin-Minggu).'];
        }

        if ($errors !== []) {
            return $this->fail('VALIDATION_ERROR', 'Data kelompok tidak valid.', 422, $errors);
        }

        $db = db_connect();

        if ($db->table('groups')->where('name', $name)->countAllResults() > 0) {
            return $this->fail('VALIDATION_ERROR', 'Nama kelompok sudah dipakai.', 422, [
                'name' => ['Nama kelompok sudah dipakai.'],
            ]);
        }

        $now = TimeService::toStorage(TimeService::now());

        $db->table('groups')->insert([
            'name'              => $name,
            'timezone'          => $timezone,
            'mentoring_weekday' => $weekday,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        $id = (int) $db->insertID();

        (new AuditLogger())->log((int) $actor['id'], AuditLogger::SETTING_CHANGED, 'group', $id, [
            'action'   => 'group_created',
            'timezone' => $timezone,
        ]);

        return $this->ok(self::present($db->table('groups')->where('id', $id)->get()->getRowArray()), [], 201);
    }

    /**
     * PATCH /api/v1/admin/groups/{id}
     */
    public function update(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        if (($actor['role'] ?? '') !== 'super_admin') {
            return $this->fail('FORBIDDEN', 'Hanya super admin yang dapat mengubah kelompok.', 403);
        }

        $db  = db_connect();
        $row = $db->table('groups')->where('id', $id)->get()->getRowArray();

        if ($row === null) {
            return $this->notFound();
        }

        $payload = $this->payload();
        $update  = [];

        if (isset($payload['name'])) {
            $name = trim((string) $payload['name']);

            if ($name === '') {
                return $this->fail('VALIDATION_ERROR', 'Nama kelompok wajib diisi.', 422, [
                    'name' => ['Nama kelompok wajib diisi.'],
                ]);
            }

            $update['name'] = $name;
        }

        if (isset($payload['timezone'])) {
            $timezone = (string) $payload['timezone'];

            if (! TimeService::isAllowedTimezone($timezone)) {
                return $this->fail('VALIDATION_ERROR', 'Zona waktu tidak dikenal.', 422, [
                    'timezone' => ['Zona waktu harus Asia/Jakarta, Asia/Makassar, atau Asia/Jayapura.'],
                ]);
            }

            $update['timezone'] = $timezone;
        }

        if (isset($payload['mentoring_weekday'])) {
            $weekday = (int) $payload['mentoring_weekday'];

            if ($weekday < 1 || $weekday > 7) {
                return $this->fail('VALIDATION_ERROR', 'Hari mentoring harus 1-7.', 422, [
                    'mentoring_weekday' => ['Hari mentoring harus 1-7 (Senin-Minggu).'],
                ]);
            }

            // BR-17: mengganti hari mentoring tidak sekadar mengubah kolom.
            // Siklus berjalan selesai, satu siklus transisi menyusul, lalu
            // pola baru; sesi mendatang dipasang ulang. Dikerjakan di dalam
            // transaksi oleh CycleService.
            $otherFields = array_diff(array_keys($update), ['mentoring_weekday']);

            if ($otherFields !== []) {
                $db->table('groups')->where('id', $id)->update(array_merge($update, [
                    'updated_at' => TimeService::toStorage(TimeService::now()),
                ]));
                $update = [];
            }

            $today  = TimeService::today((string) $row['timezone']);
            $result = (new \App\Libraries\CycleService($db))->changeMentoringWeekday($id, $weekday, $today);

            (new AuditLogger())->log((int) $actor['id'], AuditLogger::MENTORING_WEEKDAY_CHANGED, 'group', $id, [
                'from'           => (int) $row['mentoring_weekday'],
                'to'             => $weekday,
                'cycles_created' => $result['cycles_created'],
                'sessions_moved' => $result['sessions_moved'],
            ]);

            return $this->ok(self::present($db->table('groups')->where('id', $id)->get()->getRowArray()));
        }

        if ($update === []) {
            return $this->ok(self::present($row));
        }

        $update['updated_at'] = TimeService::toStorage(TimeService::now());

        $db->table('groups')->where('id', $id)->update($update);

        (new AuditLogger())->log((int) $actor['id'], AuditLogger::SETTING_CHANGED, 'group', $id, [
            'action' => 'group_updated',
            'fields' => array_keys($update),
        ]);

        return $this->ok(self::present($db->table('groups')->where('id', $id)->get()->getRowArray()));
    }

    /**
     * PUT /api/v1/admin/groups/{id}/mentors (super admin, FR-AUTH-09)
     *
     * Replaces the mentor assignment for the group.
     */
    public function setMentors(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        if (($actor['role'] ?? '') !== 'super_admin') {
            return $this->fail('FORBIDDEN', 'Hanya super admin yang dapat menugaskan pembina.', 403);
        }

        $db  = db_connect();
        $row = $db->table('groups')->where('id', $id)->get()->getRowArray();

        if ($row === null) {
            return $this->notFound();
        }

        $payload = $this->payload();
        $userIds = $payload['user_ids'] ?? [];

        if (! is_array($userIds)) {
            return $this->fail('VALIDATION_ERROR', 'user_ids harus berupa daftar.', 422, [
                'user_ids' => ['user_ids harus berupa daftar.'],
            ]);
        }

        $clean = [];

        foreach ($userIds as $userId) {
            $candidate = (int) $userId;
            $user      = $db->table('users')->where('id', $candidate)->get()->getRowArray();

            if ($user === null || ! in_array($user['role'], ['admin', 'super_admin'], true)) {
                return $this->fail('VALIDATION_ERROR', 'Hanya akun pembina yang dapat ditugaskan.', 422, [
                    'user_ids' => ['Hanya akun pembina yang dapat ditugaskan.'],
                ]);
            }

            $clean[] = $candidate;
        }

        $clean = array_values(array_unique($clean));
        $now   = TimeService::toStorage(TimeService::now());

        $db->transBegin();

        try {
            $db->table('group_mentors')->where('group_id', $id)->delete();

            foreach ($clean as $userId) {
                $db->table('group_mentors')->insert([
                    'group_id'   => $id,
                    'user_id'    => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();

            throw $e;
        }

        (new AuditLogger())->log((int) $actor['id'], AuditLogger::SETTING_CHANGED, 'group', $id, [
            'action'   => 'mentors_assigned',
            'user_ids' => $clean,
        ]);

        return $this->ok(['group_id' => $id, 'user_ids' => $clean]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'id'                => (int) $row['id'],
            'name'              => $row['name'],
            'timezone'          => $row['timezone'],
            'mentoring_weekday' => (int) $row['mentoring_weekday'],
            'created_at'        => $row['created_at'],
            'updated_at'        => $row['updated_at'],
        ];
    }
}
