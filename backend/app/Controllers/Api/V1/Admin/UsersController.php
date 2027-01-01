<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Libraries\ApiResponse;
use App\Libraries\XlsxReader;
use App\Models\UserModel;
use App\Services\AuthService;
use App\Services\UserService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * /api/v1/admin/users (FR-AUTH-01, 04, 05, 08).
 *
 * Every listing and lookup is limited to the actor's groups; anything else is
 * answered 404 (SEC-02).
 */
class UsersController extends BaseApiController
{
    /**
     * GET /api/v1/admin/users
     */
    public function index(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $filter = [];

        $role    = $this->request->getGet('role');
        $groupId = $this->request->getGet('group_id');

        if (is_string($role) && $role !== '') {
            if (! in_array($role, config('Auth')->roles, true)) {
                return $this->fail('VALIDATION_ERROR', 'Filter peran tidak dikenal.', 422, [
                    'role' => ['Peran tidak dikenal.'],
                ]);
            }

            $filter['role'] = $role;
        }

        if ($groupId !== null && $groupId !== '') {
            if (! is_string($groupId) || preg_match('/^[1-9]\d*$/', trim($groupId)) !== 1) {
                return $this->fail('VALIDATION_ERROR', 'Filter kelompok tidak valid.', 422, [
                    'group_id' => ['Filter kelompok harus bilangan bulat positif.'],
                ]);
            }

            $filter['group_id'] = (int) trim($groupId);
        }

        $users = (new UserService())->listUsers($actor, $filter);

        $pagination = $this->pagination();
        $offset     = ($pagination['page'] - 1) * $pagination['per_page'];
        $slice      = array_slice($users, $offset, $pagination['per_page']);

        $data = array_map(static fn (array $u): array => UserModel::present($u), $slice);

        return $this->ok($data, ApiResponse::paginationMeta(
            $pagination['page'],
            $pagination['per_page'],
            count($users)
        ));
    }

    /**
     * POST /api/v1/admin/users (FR-AUTH-01)
     *
     * Creates a waiting participant account and returns the temporary password
     * exactly once.
     */
    public function create(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $payload = $this->payload();

        // SEC-03: only whitelisted fields are read. role, must_change_password
        // and deactivated_at are never accepted from the client.
        $input = [
            'username'          => (string) ($payload['username'] ?? ''),
            'name'              => (string) ($payload['name'] ?? ''),
            'gender'            => (string) ($payload['gender'] ?? ''),
            'group_id'          => (int) ($payload['group_id'] ?? 0),
            'planned_join_date' => isset($payload['planned_join_date']) && $payload['planned_join_date'] !== ''
                ? (string) $payload['planned_join_date']
                : null,
        ];

        $result = (new UserService())->createParticipant($actor, $input);

        if (! $result['ok']) {
            if (($result['error'] ?? '') === 'NOT_FOUND') {
                return $this->notFound();
            }

            return $this->fail(
                $result['error'] ?? 'VALIDATION_ERROR',
                'Data peserta tidak valid.',
                $result['status'] ?? 422,
                $result['fields'] ?? []
            );
        }

        return $this->ok([
            'user'               => UserModel::present($result['user']),
            // Shown once. The admin reads it to the participant; it is never
            // retrievable again (FR-AUTH-07).
            'temporary_password' => $result['temporary_password'],
        ], [], 201);
    }

    /**
     * GET /api/v1/admin/users/{id}
     */
    public function show(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $user = (new UserService())->findInScope($actor, $id);

        if ($user === null) {
            return $this->notFound();
        }

        return $this->ok(UserModel::present($user));
    }

    /**
     * POST /api/v1/admin/users/{id}/reset-password (FR-AUTH-04, 07)
     *
     * An admin may only reset a participant in their own group; an admin can
     * never reset another admin.
     */
    public function resetPassword(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $target = (new UserService())->findInScope($actor, $id);

        if ($target === null) {
            return $this->notFound();
        }

        // FR-AUTH-04: an admin cannot reset another admin or super admin.
        if ($target['role'] !== 'user' && ($actor['role'] ?? '') !== 'super_admin') {
            return $this->fail('FORBIDDEN', 'Anda tidak dapat mereset password akun pembina lain.', 403);
        }

        $temporary = (new AuthService())->resetPassword($target, (int) $actor['id']);

        $refreshed = (new UserService())->find($id);

        return $this->ok([
            'temporary_password' => $temporary,
            'expires_at'         => $refreshed['temp_password_expires_at'] ?? null,
        ]);
    }

    /**
     * POST /api/v1/admin/users/{id}/deactivate (FR-AUTH-08, BR-15)
     */
    public function deactivate(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new UserService())->deactivate($actor, $id);

        if (! $result['ok']) {
            $code = $result['error'] ?? 'NOT_FOUND';

            if ($code === 'NOT_FOUND') {
                return $this->notFound();
            }

            if ($code === 'FORBIDDEN') {
                return $this->fail('FORBIDDEN', 'Anda tidak dapat menonaktifkan akun ini.', 403);
            }

            if ($code === 'LAST_SUPER_ADMIN') {
                return $this->fail('LAST_SUPER_ADMIN', 'Super admin aktif terakhir tidak dapat dinonaktifkan.', 409);
            }

            return $this->fail($code, 'Akun tidak dapat dinonaktifkan.', $result['status'] ?? 422);
        }

        return $this->ok(['deactivated' => true]);
    }

    /**
     * PATCH /api/v1/admin/users/{id} (FR-AUTH-05)
     *
     * Hanya field peserta yang diizinkan; role, password, dan status akun
     * ditolak (SEC-03).
     */
    public function update(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new UserService())->updateParticipant($actor, $id, $this->payload());

        if (! $result['ok']) {
            $code = $result['error'] ?? 'VALIDATION_ERROR';

            if ($code === 'NOT_FOUND') {
                return $this->notFound();
            }

            if ($code === 'FORBIDDEN') {
                return $this->fail('FORBIDDEN', 'Anda tidak dapat mengubah akun ini.', 403);
            }

            return $this->fail($code, 'Data peserta tidak valid.', $result['status'] ?? 422, $result['fields'] ?? []);
        }

        return $this->ok(UserModel::present($result['user']));
    }

    /**
     * POST /api/v1/admin/users/import (FR-AUTH-01)
     *
     * Menerima berkas .xlsx (multipart `file`) atau `file_base64`. Semua akun
     * dibuat atomik; daftar password sementara dikembalikan sekali.
     */
    public function import(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $binary = null;
        $file   = $this->request->getFile('file');

        if ($file !== null && $file->isValid()) {
            if ($file->getSize() > 2 * 1024 * 1024) {
                return $this->fail('VALIDATION_ERROR', 'Berkas terlalu besar.', 422, [
                    'file' => ['Ukuran berkas maksimal 2 MB.'],
                ]);
            }

            $binary = file_get_contents($file->getTempName());
        } else {
            $payload = $this->payload();
            $encoded = $payload['file_base64'] ?? null;

            if (is_string($encoded) && $encoded !== '') {
                $decoded = base64_decode($encoded, true);

                if ($decoded !== false) {
                    if (strlen($decoded) > 2 * 1024 * 1024) {
                        return $this->fail('VALIDATION_ERROR', 'Berkas terlalu besar.', 422, [
                            'file' => ['Ukuran berkas maksimal 2 MB.'],
                        ]);
                    }

                    $binary = $decoded;
                }
            }
        }

        if (! is_string($binary) || $binary === '') {
            return $this->fail('VALIDATION_ERROR', 'Berkas impor wajib diunggah.', 422, [
                'file' => ['Unggah berkas .xlsx maksimal 2 MB.'],
            ]);
        }

        if (! str_starts_with($binary, "PK\x03\x04")) {
            return $this->fail('VALIDATION_ERROR', 'Berkas harus berformat .xlsx.', 422, [
                'file' => ['Berkas harus berformat .xlsx.'],
            ]);
        }

        try {
            $rows = XlsxReader::readRows($binary);
        } catch (\Throwable $e) {
            return $this->fail('VALIDATION_ERROR', 'Berkas tidak dapat dibaca.', 422, [
                'file' => ['Berkas .xlsx rusak atau tidak didukung.'],
            ]);
        }

        $result = (new UserService())->importParticipants($actor, $rows);

        if (! $result['ok']) {
            return $this->fail(
                $result['error'] ?? 'VALIDATION_ERROR',
                $result['message'] ?? 'Impor gagal.',
                $result['status'] ?? 422,
                $result['fields'] ?? []
            );
        }

        return $this->ok([
            'count'   => $result['count'],
            'created' => $result['created'],
        ], [], 201);
    }

    /**
     * POST /api/v1/admin/users/{id}/reactivate (FR-AUTH-08, BR-20)
     */
    public function reactivate(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new UserService())->reactivate($actor, $id, $this->payload());

        if (! $result['ok']) {
            $code = $result['error'] ?? 'VALIDATION_ERROR';

            if ($code === 'NOT_FOUND') {
                return $this->notFound();
            }

            if ($code === 'NOT_DEACTIVATED') {
                return $this->fail('NOT_DEACTIVATED', 'Akun tidak dalam keadaan nonaktif.', 409);
            }

            return $this->fail($code, 'Akun tidak dapat diaktifkan kembali.', $result['status'] ?? 422, $result['fields'] ?? []);
        }

        return $this->ok([
            'reactivated' => true,
            'user'        => UserModel::present($result['user']),
        ]);
    }

    /**
     * POST /api/v1/admin/users/{id}/memberships (FR-AUTH-05, BR-02, BR-15)
     */
    public function openMembership(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new UserService())->openMembership($actor, $id, $this->payload());

        if (! $result['ok']) {
            $code = $result['error'] ?? 'VALIDATION_ERROR';

            if ($code === 'NOT_FOUND') {
                return $this->notFound();
            }

            if ($code === 'FORBIDDEN') {
                return $this->fail('FORBIDDEN', 'Pindah kelompok hanya dapat dilakukan super admin.', 403);
            }

            if ($code === 'PRIVACY_CONSENT_REQUIRED') {
                return $this->fail($code, $result['message'] ?? 'Persetujuan privasi belum tercatat.', 422, $result['fields'] ?? []);
            }

            return $this->fail($code, 'Keanggotaan tidak valid.', $result['status'] ?? 422, $result['fields'] ?? []);
        }

        return $this->ok($this->presentMembership($result['membership']), [], 201);
    }

    /**
     * POST /api/v1/admin/users/{id}/memberships/close (FR-AUTH-05, BR-15)
     */
    public function closeMembership(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new UserService())->closeMembership($actor, $id, $this->payload());

        if (! $result['ok']) {
            $code = $result['error'] ?? 'VALIDATION_ERROR';

            if ($code === 'NOT_FOUND') {
                return $this->notFound();
            }

            return $this->fail($code, 'Keanggotaan tidak dapat ditutup.', $result['status'] ?? 422, $result['fields'] ?? []);
        }

        return $this->ok($this->presentMembership($result['membership']));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentMembership(array $row): array
    {
        return [
            'id'          => (int) ($row['id'] ?? 0),
            'user_id'     => (int) ($row['user_id'] ?? 0),
            'group_id'    => (int) ($row['group_id'] ?? 0),
            'joined_date' => $row['joined_date'] ?? null,
            'left_date'   => $row['left_date'] ?? null,
            'cancelled'   => (bool) ($row['cancelled'] ?? false),
        ];
    }

    /**
     * PUT /api/v1/admin/users/{id}/role (FR-AUTH-08)
     *
     * Super admin only. The role field is rejected on every other route (SEC-03).
     */
    public function changeRole(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $payload = $this->payload();
        $role    = (string) ($payload['role'] ?? '');

        $result = (new UserService())->changeRole($actor, $id, $role);

        if (! $result['ok']) {
            $code = $result['error'] ?? 'VALIDATION_ERROR';
            $message = match ($code) {
                'FORBIDDEN'        => 'Anda tidak dapat mengubah peran akun ini.',
                'NOT_FOUND'        => 'Sumber daya tidak ditemukan.',
                'LAST_SUPER_ADMIN' => 'Super admin aktif terakhir tidak dapat diturunkan perannya.',
                default            => 'Peran tidak valid.',
            };

            return $this->fail($code, $message, $result['status'] ?? 422, $result['fields'] ?? []);
        }

        return $this->ok(['role' => $role]);
    }
}
