<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\GroupScope;
use App\Libraries\PasswordService;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Account administration (FR-AUTH-01, 05, 08, 09; BR-14, BR-15).
 *
 * No public registration: every account is created here by an admin (for their
 * own group) or by a super admin. New participant accounts start in a waiting
 * state (must_change_password = 1, pending_group_id set) and do not become
 * participants until they accept the privacy notice (BR-14).
 */
final class UserService
{
    private BaseConnection $db;
    private GroupScope $scope;
    private AuditLogger $audit;

    public function __construct(?BaseConnection $db = null, ?GroupScope $scope = null, ?AuditLogger $audit = null)
    {
        $this->db    = $db ?? db_connect();
        $this->scope = $scope ?? new GroupScope($this->db);
        $this->audit = $audit ?? new AuditLogger($this->db);
    }

    /**
     * Create a waiting participant account.
     *
     * @param array<string, mixed> $actor
     * @param array{username: string, name: string, gender: string, group_id: int, planned_join_date?: string|null} $input
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, user?: array<string, mixed>, temporary_password?: string}
     */
    public function createParticipant(array $actor, array $input): array
    {
        $errors = $this->validateParticipantInput($input);

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        // FR-AUTH-09: a group outside the mentor's scope is answered 404,
        // never 403, so its existence is not leaked.
        if (! $this->scope->canManageGroup($actor, (int) $input['group_id'])) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($this->usernameExists($input['username'])) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['username' => ['Username sudah dipakai.']],
            ];
        }

        $temporary = PasswordService::generateTemporary();

        $now = TimeService::now();
        $expires = $now->modify(sprintf('+%d seconds', config('Auth')->tempPasswordTtlNewAccount));

        $row = [
            'username'                 => $input['username'],
            'name'                     => $input['name'],
            'role'                     => 'user',
            'gender'                   => $input['gender'],
            'password_hash'            => PasswordService::hash($temporary),
            'must_change_password'     => 1,
            'temp_password_expires_at' => TimeService::toStorage($expires),
            'pending_group_id'         => (int) $input['group_id'],
            'planned_join_date'        => $input['planned_join_date'] ?? null,
            'deactivated_at'           => null,
            'anonymized_at'            => null,
            'created_at'               => TimeService::toStorage($now),
            'updated_at'               => TimeService::toStorage($now),
        ];

        $this->db->table('users')->insert($row);
        $id = (int) $this->db->insertID();

        $this->audit->log((int) $actor['id'], AuditLogger::USER_CREATED, 'user', $id, [
            'group_id' => (int) $input['group_id'],
            'role'     => 'user',
        ]);

        return [
            'ok'                 => true,
            'user'               => $this->find($id),
            'temporary_password' => $temporary,
        ];
    }

    /**
     * List accounts inside the actor's scope.
     *
     * @param array<string, mixed> $actor
     * @param array{group_id?: int|null, role?: string|null} $filter
     *
     * @return list<array<string, mixed>>
     */
    public function listUsers(array $actor, array $filter = []): array
    {
        $groupIds = $this->scope->manageableGroupIds($actor);

        if ($groupIds === []) {
            return [];
        }

        $builder = $this->db->table('users')->select('users.*');

        if (isset($filter['role']) && $filter['role'] !== null) {
            $builder->where('role', $filter['role']);
        }

        if (isset($filter['group_id']) && $filter['group_id'] !== null) {
            $groupId = (int) $filter['group_id'];

            if (! in_array($groupId, $groupIds, true)) {
                return [];
            }

            $builder->groupStart()
                ->where('pending_group_id', $groupId)
                ->orWhereIn('id', $this->memberIdsOfGroup($groupId))
                ->groupEnd();
        } else {
            // No explicit group filter: restrict to the actor's groups so an
            // out-of-scope account is never listed (SEC-02).
            $builder->groupStart()
                ->whereIn('pending_group_id', $groupIds)
                ->orWhereIn('id', $this->memberIdsOfGroups($groupIds))
                ->groupEnd();
        }

        return $builder->orderBy('id', 'ASC')->get()->getResultArray();
    }

    /**
     * Active member ids of one group.
     *
     * @return list<int>
     */
    private function memberIdsOfGroup(int $groupId): array
    {
        return $this->memberIdsOfGroups([$groupId]);
    }

    /**
     * Active member ids of several groups.
     *
     * @param list<int> $groupIds
     *
     * @return list<int>
     */
    private function memberIdsOfGroups(array $groupIds): array
    {
        if ($groupIds === []) {
            return [0];
        }

        $rows = $this->db->table('group_memberships')
            ->select('user_id')
            ->whereIn('group_id', $groupIds)
            ->where('left_date IS NULL', null, false)
            ->get()
            ->getResultArray();

        $ids = array_map(static fn (array $r): int => (int) $r['user_id'], $rows);

        return $ids === [] ? [0] : array_values(array_unique($ids));
    }

    /**
     * A single account, or null when it is outside the actor's scope.
     *
     * @param array<string, mixed> $actor
     *
     * @return array<string, mixed>|null
     */
    public function findInScope(array $actor, int $userId): ?array
    {
        $user = $this->find($userId);

        if ($user === null) {
            return null;
        }

        if (($actor['role'] ?? '') === 'super_admin') {
            return $user;
        }

        $groupIds = $this->scope->manageableGroupIds($actor);

        if ($user['pending_group_id'] !== null && in_array((int) $user['pending_group_id'], $groupIds, true)) {
            return $user;
        }

        $membership = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->whereIn('group_id', $groupIds === [] ? [0] : $groupIds)
            ->where('left_date IS NULL', null, false)
            ->get()
            ->getRowArray();

        return $membership === null ? null : $user;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $userId): ?array
    {
        return $this->db->table('users')->where('id', $userId)->get()->getRowArray();
    }

    /**
     * FR-AUTH-08: only a super admin may grant or revoke a privileged role.
     *
     * @return array{ok: bool, error?: string, status?: int}
     */
    public function changeRole(array $actor, int $userId, string $role): array
    {
        if (($actor['role'] ?? '') !== 'super_admin') {
            return ['ok' => false, 'error' => 'FORBIDDEN', 'status' => 403];
        }

        if (! in_array($role, config('Auth')->roles, true)) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['role' => ['Peran tidak dikenal.']],
            ];
        }

        $target = $this->find($userId);

        if ($target === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $this->db->table('users')
            ->where('id', $userId)
            ->update(['role' => $role, 'updated_at' => TimeService::toStorage(TimeService::now())]);

        $this->audit->log((int) $actor['id'], AuditLogger::ROLE_CHANGED, 'user', $userId, [
            'old_role' => $target['role'],
            'new_role' => $role,
        ]);

        return ['ok' => true];
    }

    /**
     * FR-AUTH-08: deactivation closes memberships (BR-15) and revokes tokens.
     *
     * @return array{ok: bool, error?: string, status?: int}
     */
    public function deactivate(array $actor, int $userId): array
    {
        $target = $this->findInScope($actor, $userId);

        if ($target === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $now = TimeService::now();
        $nowStr = TimeService::toStorage($now);

        $this->db->transBegin();

        try {
            $this->db->table('users')->where('id', $userId)
                ->update(['deactivated_at' => $nowStr, 'updated_at' => $nowStr]);

            // BR-15: memberships close on D-1 in the group's timezone.
            $memberships = $this->db->table('group_memberships')
                ->where('user_id', $userId)
                ->where('left_date IS NULL', null, false)
                ->get()
                ->getResultArray();

            foreach ($memberships as $membership) {
                $group = $this->db->table('groups')->where('id', (int) $membership['group_id'])->get()->getRowArray();
                $timezone = $group['timezone'] ?? config('Auth')->defaultTimezone;
                $leftDate = TimeService::addDays(TimeService::today($timezone), -1);

                if ($leftDate < $membership['joined_date']) {
                    $this->db->table('group_memberships')->where('id', (int) $membership['id'])->delete();

                    continue;
                }

                $this->db->table('group_memberships')->where('id', (int) $membership['id'])
                    ->update(['left_date' => $leftDate, 'updated_at' => $nowStr]);
            }

            // Revoke every live token so the deactivated account is locked out.
            $this->db->table('auth_tokens')
                ->where('user_id', $userId)
                ->where('revoked_at IS NULL', null, false)
                ->update(['revoked_at' => $nowStr, 'updated_at' => $nowStr]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        $this->audit->log((int) $actor['id'], AuditLogger::USER_DEACTIVATED, 'user', $userId);

        return ['ok' => true];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, list<string>>
     */
    private function validateParticipantInput(array $input): array
    {
        $errors = [];

        $username = (string) ($input['username'] ?? '');

        if ($username === '') {
            $errors['username'] = ['Username wajib diisi.'];
        } elseif (! preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
            $errors['username'] = ['Username 3-64 karakter, hanya huruf, angka, titik, garis bawah, atau tanda hubung.'];
        }

        $name = trim((string) ($input['name'] ?? ''));

        if ($name === '') {
            $errors['name'] = ['Nama wajib diisi.'];
        } elseif (mb_strlen($name) > 150) {
            $errors['name'] = ['Nama maksimal 150 karakter.'];
        }

        $gender = $input['gender'] ?? null;

        if (! in_array($gender, ['L', 'P'], true)) {
            $errors['gender'] = ['Jenis kelamin harus L atau P.'];
        }

        if (! isset($input['group_id']) || (int) $input['group_id'] <= 0) {
            $errors['group_id'] = ['Kelompok wajib dipilih.'];
        }

        $planned = $input['planned_join_date'] ?? null;

        if ($planned !== null && $planned !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', (string) $planned);

            if ($parsed === false || $parsed->format('Y-m-d') !== $planned) {
                $errors['planned_join_date'] = ['Tanggal bergabung harus berformat YYYY-MM-DD.'];
            }
        }

        // PO-01/BR-14: no age or birth date is collected. Any such field in the
        // payload is ignored rather than rejected (SEC-03 whitelist).

        return $errors;
    }

    private function usernameExists(string $username): bool
    {
        return $this->db->table('users')->where('username', $username)->countAllResults() > 0;
    }
}
