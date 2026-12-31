<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Libraries\ApiResponse;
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
            $filter['group_id'] = (int) $groupId;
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

        if (($actor['role'] ?? '') !== 'super_admin' && ($actor['id'] ?? 0) === $id) {
            return $this->fail('FORBIDDEN', 'Anda tidak dapat menonaktifkan akun sendiri.', 403);
        }

        $result = (new UserService())->deactivate($actor, $id);

        if (! $result['ok']) {
            return $this->notFound();
        }

        return $this->ok(['deactivated' => true]);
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
            return $this->fail(
                $result['error'] ?? 'VALIDATION_ERROR',
                $result['error'] === 'FORBIDDEN'
                    ? 'Hanya super admin yang dapat mengubah peran.'
                    : ($result['error'] === 'NOT_FOUND' ? 'Sumber daya tidak ditemukan.' : 'Peran tidak valid.'),
                $result['status'] ?? 422,
                $result['fields'] ?? []
            );
        }

        return $this->ok(['role' => $role]);
    }
}
