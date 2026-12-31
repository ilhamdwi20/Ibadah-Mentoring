<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\GroupScope;
use App\Libraries\MembershipRules;
use App\Libraries\PasswordService;
use App\Libraries\TimeService;
use App\Libraries\XlsxReader;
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
            ->groupStart()
                ->where('left_date IS NULL', null, false)
                // Akun nonaktif dengan keanggotaan historis di kelompok ini
                // tetap muncul agar bisa dilihat dan diaktifkan kembali.
                ->orWhere('user_id IN (SELECT id FROM users WHERE deactivated_at IS NOT NULL)', null, false)
            ->groupEnd()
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
            ->groupStart()
                ->where('left_date IS NULL', null, false)
                // Akun nonaktif tetap terlihat oleh pembina kelompok asal
                // agar dapat diaktifkan kembali (FR-AUTH-08) dan historinya
                // tidak hilang.
                ->orWhere('user_id IN (SELECT id FROM users WHERE deactivated_at IS NOT NULL)', null, false)
            ->groupEnd()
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

        // FR-AUTH-08: nobody can change their own role; the last active super
        // admin cannot be demoted or the installation would be locked out.
        if ((int) ($actor['id'] ?? 0) === $userId) {
            return ['ok' => false, 'error' => 'FORBIDDEN', 'status' => 403];
        }

        $target = $this->find($userId);

        if ($target === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($target['role'] === 'super_admin'
            && $role !== 'super_admin'
            && $target['deactivated_at'] === null
            && $this->activeSuperAdminCount($userId) === 0) {
            return ['ok' => false, 'error' => 'LAST_SUPER_ADMIN', 'status' => 409];
        }

        $now = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $this->db->table('users')
                ->where('id', $userId)
                ->update(['role' => $role, 'updated_at' => $now]);

            if ($target['role'] !== $role) {
                // Peran baru langsung berlaku karena token membaca baris user;
                // sesi lama tetap dicabut agar klien memuat ulang identitas.
                $this->db->table('auth_tokens')
                    ->where('user_id', $userId)
                    ->where('revoked_at IS NULL', null, false)
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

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
        // FR-AUTH-08: tidak ada yang boleh menonaktifkan akun sendiri,
        // termasuk super admin.
        if ((int) ($actor['id'] ?? 0) === $userId) {
            return ['ok' => false, 'error' => 'FORBIDDEN', 'status' => 403];
        }

        // Admin hanya boleh menonaktifkan peserta; akun pengelola lain hanya
        // oleh super admin.
        $raw = $this->find($userId);

        if ($raw === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($raw['role'] !== 'user' && ($actor['role'] ?? '') !== 'super_admin') {
            return ['ok' => false, 'error' => 'FORBIDDEN', 'status' => 403];
        }

        $target = $this->findInScope($actor, $userId);

        if ($target === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($target['role'] === 'super_admin'
            && $target['deactivated_at'] === null
            && $this->activeSuperAdminCount($userId) === 0) {
            return ['ok' => false, 'error' => 'LAST_SUPER_ADMIN', 'status' => 409];
        }

        if ($target['deactivated_at'] !== null) {
            return ['ok' => true];
        }

        $now = TimeService::now();
        $nowStr = TimeService::toStorage($now);

        $this->db->transBegin();

        try {
            $this->db->table('users')->where('id', $userId)
                ->update(['deactivated_at' => $nowStr, 'updated_at' => $nowStr]);

            // BR-15: memberships close on D-1, or the latest closed-session
            // date if that is later, in the group's timezone.
            $memberships = $this->db->table('group_memberships')
                ->where('user_id', $userId)
                ->where('left_date IS NULL', null, false)
                ->get()
                ->getResultArray();

            foreach ($memberships as $membership) {
                $groupId  = (int) $membership['group_id'];
                $timezone = MembershipRules::groupTimezone($this->db, $groupId);
                $today    = TimeService::today($timezone);
                $leftDate = MembershipRules::closingLeftDate($this->db, $groupId, $today, $timezone);

                if ($leftDate < $membership['joined_date']) {
                    $id = (int) $membership['id'];
                    $this->db->table('group_memberships')->where('id', $id)->delete();

                    // Akun yang belum pernah menjadi peserta aktif (keanggotaan
                    // batal) tetap menunggu di kelompok semula agar dapat
                    // menyetujui ulang dan bergabung kembali (BR-20).
                    $this->db->table('users')->where('id', $userId)
                        ->where('pending_group_id', null)
                        ->update(['pending_group_id' => $groupId, 'updated_at' => $nowStr]);

                    $this->audit->log((int) $actor['id'], AuditLogger::MEMBERSHIP_CLOSED, 'group_membership', $id, [
                        'group_id'  => $groupId,
                        'user_id'   => $userId,
                        'cancelled' => true,
                        'reason'    => 'deactivated',
                    ]);

                    continue;
                }

                $id = (int) $membership['id'];
                $this->db->table('group_memberships')->where('id', $id)
                    ->update(['left_date' => $leftDate, 'updated_at' => $nowStr]);

                $this->audit->log((int) $actor['id'], AuditLogger::MEMBERSHIP_CLOSED, 'group_membership', $id, [
                    'group_id'  => $groupId,
                    'user_id'   => $userId,
                    'left_date' => $leftDate,
                    'reason'    => 'deactivated',
                ]);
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
     * PATCH /admin/users/{id} (FR-AUTH-05, SEC-03).
     *
     * Hanya field data peserta yang boleh diubah di sini. role, password,
     * deactivated_at, dan field lain ditolak.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, string|list<string>>, user?: array<string, mixed>}
     */
    public function updateParticipant(array $actor, int $userId, array $payload): array
    {
        $allowed = ['name', 'gender', 'group_id', 'planned_join_date'];
        $errors  = [];

        foreach (array_keys($payload) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        if ($payload === []) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['payload' => ['Tidak ada field yang diubah.']],
            ];
        }

        $target = $this->findInScope($actor, $userId);

        if ($target === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($target['role'] !== 'user') {
            return ['ok' => false, 'error' => 'FORBIDDEN', 'status' => 403];
        }

        $updates = [];

        if (array_key_exists('name', $payload)) {
            $name = is_string($payload['name']) ? trim($payload['name']) : '';

            if ($name === '') {
                $errors['name'] = ['Nama wajib diisi.'];
            } elseif (mb_strlen($name) > 150) {
                $errors['name'] = ['Nama maksimal 150 karakter.'];
            } else {
                $updates['name'] = $name;
            }
        }

        if (array_key_exists('gender', $payload)) {
            if (! in_array($payload['gender'], ['L', 'P'], true)) {
                $errors['gender'] = ['Jenis kelamin harus L atau P.'];
            } else {
                $updates['gender'] = (string) $payload['gender'];
            }
        }

        $activeMembership = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('left_date IS NULL', null, false)
            ->get()
            ->getRowArray();

        if (array_key_exists('group_id', $payload)) {
            $groupId = $this->parsePositiveInt($payload['group_id']);

            if ($groupId === null) {
                $errors['group_id'] = ['Kelompok tidak valid.'];
            } elseif (! $this->scope->canManageGroup($actor, $groupId)) {
                return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
            } elseif ($activeMembership !== null) {
                if ((int) $activeMembership['group_id'] !== $groupId) {
                    $errors['group_id'] = ['Peserta aktif tidak dapat dipindahkan lewat endpoint ini.'];
                }
            } elseif ($target['pending_group_id'] !== null || $target['role'] === 'user') {
                $updates['pending_group_id'] = $groupId;
            }
        }

        if (array_key_exists('planned_join_date', $payload)) {
            $planned = $payload['planned_join_date'];

            if ($planned === null || $planned === '') {
                if ($activeMembership !== null) {
                    $errors['planned_join_date'] = ['Rencana tanggal bergabung hanya untuk akun menunggu.'];
                } else {
                    $updates['planned_join_date'] = null;
                }
            } elseif (! is_string($planned) || ! self::isDate($planned)) {
                $errors['planned_join_date'] = ['Tanggal bergabung harus berformat YYYY-MM-DD.'];
            } elseif ($activeMembership !== null) {
                $errors['planned_join_date'] = ['Rencana tanggal bergabung hanya untuk akun menunggu.'];
            } else {
                $updates['planned_join_date'] = $planned;
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        $now = TimeService::toStorage(TimeService::now());
        $updates['updated_at'] = $now;

        $this->db->table('users')->where('id', $userId)->update($updates);

        $this->audit->log((int) $actor['id'], AuditLogger::USER_UPDATED, 'user', $userId, [
            'fields' => array_values(array_diff(array_keys($updates), ['updated_at'])),
        ]);

        return ['ok' => true, 'user' => $this->find($userId)];
    }

    /**
     * POST /admin/users/{id}/reactivate (FR-AUTH-08, BR-20).
     *
     * Mengaktifkan kembali akun nonaktif. Persetujuan privasi lama dicabut
     * sehingga pengguna harus menyetujui ulang sebelum menjadi peserta lagi;
     * kelompok tujuan disimpan di pending_group_id.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, string|list<string>>, user?: array<string, mixed>}
     */
    public function reactivate(array $actor, int $userId, array $payload = []): array
    {
        $errors = [];

        foreach (array_keys($payload) as $key) {
            if (! in_array((string) $key, ['group_id'], true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        $target = $this->findInScope($actor, $userId);

        if ($target === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($target['deactivated_at'] === null) {
            return ['ok' => false, 'error' => 'NOT_DEACTIVATED', 'status' => 409];
        }

        $groupIds = $this->scope->manageableGroupIds($actor);
        $pendingGroupId = null;

        if (array_key_exists('group_id', $payload)) {
            $pendingGroupId = $this->parsePositiveInt($payload['group_id']);

            if ($pendingGroupId === null) {
                return [
                    'ok'     => false,
                    'error'  => 'VALIDATION_ERROR',
                    'status' => 422,
                    'fields' => ['group_id' => ['Kelompok tidak valid.']],
                ];
            }

            if (! in_array($pendingGroupId, $groupIds, true)) {
                return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
            }
        } else {
            // Ambil kelompok dari keanggotaan terakhir yang masih dalam
            // cakupan aktor.
            $rows = $this->db->table('group_memberships')
                ->select('group_id')
                ->where('user_id', $userId)
                ->orderBy('joined_date', 'DESC')
                ->orderBy('id', 'DESC')
                ->get()
                ->getResultArray();

            foreach ($rows as $row) {
                $candidate = (int) $row['group_id'];

                if (in_array($candidate, $groupIds, true)) {
                    $pendingGroupId = $candidate;

                    break;
                }
            }

            if ($pendingGroupId === null && $target['pending_group_id'] !== null
                && in_array((int) $target['pending_group_id'], $groupIds, true)) {
                $pendingGroupId = (int) $target['pending_group_id'];
            }
        }

        $now = TimeService::toStorage(TimeService::now());
        $updates = [
            'deactivated_at' => null,
            'updated_at'     => $now,
        ];

        if ($target['role'] === 'user') {
            $active = $this->db->table('group_memberships')
                ->where('user_id', $userId)
                ->where('left_date IS NULL', null, false)
                ->countAllResults();

            if ($active === 0) {
                $updates['pending_group_id'] = $pendingGroupId;
            }
        }

        $this->db->transBegin();

        try {
            $this->db->table('users')->where('id', $userId)->update($updates);

            // BR-20: pengaktifan kembali memerlukan persetujuan baru. Hanya
            // akun peserta yang memiliki persetujuan privasi.
            $revokedConsents = 0;

            if ($target['role'] === 'user') {
                $this->db->table('consents')
                    ->where('user_id', $userId)
                    ->where('type', 'privacy')
                    ->where('revoked_at IS NULL', null, false)
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);

                $revokedConsents = $this->db->affectedRows();
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        $this->audit->log((int) $actor['id'], AuditLogger::USER_REACTIVATED, 'user', $userId, [
            'pending_group_id'      => $updates['pending_group_id'] ?? null,
            'privacy_consent_reset' => $revokedConsents,
        ]);

        return ['ok' => true, 'user' => $this->find($userId)];
    }

    /**
     * POST /admin/users/{id}/memberships (FR-AUTH-05, BR-02, BR-15, BR-14).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, string|list<string>>, membership?: array<string, mixed>}
     */
    public function openMembership(array $actor, int $userId, array $payload): array
    {
        $allowed = ['group_id', 'joined_date'];
        $errors  = [];

        foreach (array_keys($payload) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        $groupId = $this->parsePositiveInt($payload['group_id'] ?? null);

        if ($groupId === null) {
            $errors['group_id'] = ['Kelompok tidak valid.'];
        }

        $joinedDate = $payload['joined_date'] ?? null;

        if (! is_string($joinedDate) || ! self::isDate($joinedDate)) {
            $errors['joined_date'] = ['Tanggal bergabung harus berformat YYYY-MM-DD.'];
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        if (! $this->scope->canManageGroup($actor, $groupId)) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $target = $this->findInScope($actor, $userId);

        if ($target === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($target['role'] !== 'user') {
            return ['ok' => false, 'error' => 'NOT_APPLICABLE', 'status' => 422, 'fields' => ['user' => ['Akun pengelola tidak memiliki keanggotaan kelompok.']]];
        }

        $timezone = MembershipRules::groupTimezone($this->db, $groupId);
        $today    = TimeService::today($timezone);

        // BR-14 / FR-PRV-01: keanggotaan tidak boleh dimulai sebelum
        // persetujuan privasi tercatat.
        $consents = new ConsentService($this->db);
        $activeConsent = $consents->active($userId, 'privacy');

        if ($activeConsent === null || ! $consents->isGranted($userId, 'privacy')) {
            return [
                'ok'      => false,
                'error'   => 'PRIVACY_CONSENT_REQUIRED',
                'status'  => 422,
                'message' => 'Persetujuan privasi belum tercatat.',
                'fields'  => ['privacy' => ['Persetujuan privasi belum tercatat.']],
            ];
        }

        $consentDate = TimeService::localDate(TimeService::fromStorage((string) $activeConsent['granted_at']), $timezone);

        if ($joinedDate < $consentDate) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['joined_date' => ['Tanggal bergabung tidak boleh sebelum tanggal persetujuan privasi.']],
            ];
        }

        $activeMemberships = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('left_date IS NULL', null, false)
            ->get()
            ->getResultArray();

        $oldToClose = null;

        foreach ($activeMemberships as $active) {
            if ((int) $active['group_id'] !== $groupId) {
                // BR-15: pindah kelompok hanya oleh super admin.
                if (($actor['role'] ?? '') !== 'super_admin') {
                    return ['ok' => false, 'error' => 'FORBIDDEN', 'status' => 403];
                }

                $oldToClose = $active;

                continue;
            }

            return [
                'ok'     => false,
                'error'  => 'MEMBERSHIP_OVERLAP',
                'status' => 422,
                'fields' => ['joined_date' => ['Periode keanggotaan tidak boleh tumpang tindih.']],
            ];
        }

        // BR-15: keanggotaan baru tidak boleh menambah keanggotaan pada
        // tanggal sesi closed atau tanggal dalam siklus Final.
        if (! MembershipRules::canOpen($this->db, $groupId, $joinedDate, $today)) {
            return [
                'ok'     => false,
                'error'  => 'MEMBERSHIP_LOCKED',
                'status' => 422,
                'fields' => ['joined_date' => ['Keanggotaan tidak boleh berubah pada tanggal sesi closed atau siklus Final.']],
            ];
        }

        $closeDate = null;

        if ($oldToClose !== null) {
            $oldGroupId = (int) $oldToClose['group_id'];
            $oldTz      = MembershipRules::groupTimezone($this->db, $oldGroupId);
            $oldToday   = TimeService::today($oldTz);
            $closeDate  = TimeService::addDays($joinedDate, -1);

            if (! MembershipRules::canClose($this->db, $oldGroupId, $closeDate, $oldToday)) {
                return [
                    'ok'     => false,
                    'error'  => 'MEMBERSHIP_LOCKED',
                    'status' => 422,
                    'fields' => ['joined_date' => ['Keanggotaan lama tidak boleh berubah pada tanggal sesi closed atau siklus Final.']],
                ];
            }

            // Overlap dengan keanggotaan lain (selain yang akan ditutup).
            $overlap = $this->hasOverlap($userId, $joinedDate, (int) $oldToClose['id']);

            if ($overlap) {
                return [
                    'ok'     => false,
                    'error'  => 'MEMBERSHIP_OVERLAP',
                    'status' => 422,
                    'fields' => ['joined_date' => ['Periode keanggotaan tidak boleh tumpang tindih.']],
                ];
            }
        } elseif ($this->hasOverlap($userId, $joinedDate, null)) {
            return [
                'ok'     => false,
                'error'  => 'MEMBERSHIP_OVERLAP',
                'status' => 422,
                'fields' => ['joined_date' => ['Periode keanggotaan tidak boleh tumpang tindih.']],
            ];
        }

        $now = TimeService::toStorage(TimeService::now());
        $membershipId = null;

        $this->db->transBegin();

        try {
            if ($oldToClose !== null) {
                $oldId = (int) $oldToClose['id'];

                if ($closeDate < $oldToClose['joined_date']) {
                    $this->db->table('group_memberships')->where('id', $oldId)->delete();
                } else {
                    $this->db->table('group_memberships')->where('id', $oldId)
                        ->update(['left_date' => $closeDate, 'updated_at' => $now]);
                }

                $this->audit->log((int) $actor['id'], AuditLogger::MEMBERSHIP_CLOSED, 'group_membership', $oldId, [
                    'group_id'  => (int) $oldToClose['group_id'],
                    'left_date' => $closeDate,
                    'reason'    => 'transfer',
                ]);
            }

            $this->db->table('group_memberships')->insert([
                'user_id'     => $userId,
                'group_id'    => $groupId,
                'joined_date' => $joinedDate,
                'left_date'   => null,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            $membershipId = (int) $this->db->insertID();

            if ($target['pending_group_id'] !== null) {
                $this->db->table('users')->where('id', $userId)
                    ->update(['pending_group_id' => null, 'updated_at' => $now]);
            }

            $this->audit->log((int) $actor['id'], AuditLogger::MEMBERSHIP_OPENED, 'group_membership', $membershipId, [
                'user_id'     => $userId,
                'group_id'    => $groupId,
                'joined_date' => $joinedDate,
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return [
            'ok'         => true,
            'membership' => $this->db->table('group_memberships')->where('id', $membershipId)->get()->getRowArray(),
        ];
    }

    /**
     * POST /admin/users/{id}/memberships/close (FR-AUTH-05, BR-02, BR-15).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, string|list<string>>, membership?: array<string, mixed>}
     */
    public function closeMembership(array $actor, int $userId, array $payload): array
    {
        $allowed = ['left_date', 'group_id', 'membership_id'];
        $errors  = [];

        foreach (array_keys($payload) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        $leftDate = $payload['left_date'] ?? null;

        if ($leftDate !== null && (! is_string($leftDate) || ! self::isDate($leftDate))) {
            $errors['left_date'] = ['Tanggal berakhir harus berformat YYYY-MM-DD.'];
        }

        $filterGroupId = null;

        if (array_key_exists('group_id', $payload)) {
            $filterGroupId = $this->parsePositiveInt($payload['group_id']);

            if ($filterGroupId === null) {
                $errors['group_id'] = ['Kelompok tidak valid.'];
            }
        }

        $filterMembershipId = null;

        if (array_key_exists('membership_id', $payload)) {
            $filterMembershipId = $this->parsePositiveInt($payload['membership_id']);

            if ($filterMembershipId === null) {
                $errors['membership_id'] = ['Keanggotaan tidak valid.'];
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        $target = $this->findInScope($actor, $userId);

        if ($target === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($target['role'] !== 'user') {
            return ['ok' => false, 'error' => 'NOT_APPLICABLE', 'status' => 422, 'fields' => ['user' => ['Akun pengelola tidak memiliki keanggotaan kelompok.']]];
        }

        $builder = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('left_date IS NULL', null, false);

        if ($filterGroupId !== null) {
            $builder->where('group_id', $filterGroupId);
        }

        if ($filterMembershipId !== null) {
            $builder->where('id', $filterMembershipId);
        }

        $membership = $builder->orderBy('joined_date', 'DESC')->orderBy('id', 'DESC')->get()->getRowArray();

        if ($membership === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $groupId = (int) $membership['group_id'];

        if (! $this->scope->canManageGroup($actor, $groupId)) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $timezone = MembershipRules::groupTimezone($this->db, $groupId);
        $today    = TimeService::today($timezone);
        $leftDate = $leftDate ?? MembershipRules::closingLeftDate($this->db, $groupId, $today, $timezone);

        if (! MembershipRules::canClose($this->db, $groupId, $leftDate, $today)) {
            return [
                'ok'     => false,
                'error'  => 'MEMBERSHIP_LOCKED',
                'status' => 422,
                'fields' => ['left_date' => ['Keanggotaan tidak boleh berubah pada tanggal sesi closed atau siklus Final.']],
            ];
        }

        $now = TimeService::toStorage(TimeService::now());
        $membershipId = (int) $membership['id'];

        $this->db->transBegin();

        try {
            if ($leftDate < $membership['joined_date']) {
                $this->db->table('group_memberships')->where('id', $membershipId)->delete();
            } else {
                $this->db->table('group_memberships')->where('id', $membershipId)
                    ->update(['left_date' => $leftDate, 'updated_at' => $now]);
            }

            $this->audit->log((int) $actor['id'], AuditLogger::MEMBERSHIP_CLOSED, 'group_membership', $membershipId, [
                'group_id'  => $groupId,
                'left_date' => $leftDate,
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        $fresh = $this->db->table('group_memberships')->where('id', $membershipId)->get()->getRowArray();

        return ['ok' => true, 'membership' => $fresh ?? ['id' => $membershipId, 'cancelled' => true]];
    }

    /**
     * POST /admin/users/import (FR-AUTH-01, BR-14, SEC-07).
     *
     * Menerima baris mentah lembar pertama XLSX. Bila ada satu saja baris
     * salah, tidak ada akun yang disimpan; setiap kesalahan dilaporkan per
     * baris dan kolom.
     *
     * @param array<string, mixed> $actor
     * @param list<list<string>>   $rows
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, string|list<string>>, created?: list<array<string, mixed>>, count?: int}
     */
    public function importParticipants(array $actor, array $rows): array
    {
        $aliases = [
            'nama'             => 'name',
            'name'             => 'name',
            'username'         => 'username',
            'gender'           => 'gender',
            'jenis_kelamin'    => 'gender',
            'jk'               => 'gender',
            'kelompok'         => 'group',
            'group'            => 'group',
            'group_id'         => 'group',
            'planned_join_date' => 'planned_join_date',
            'rencana_bergabung' => 'planned_join_date',
            'tanggal_bergabung' => 'planned_join_date',
            'tanggal_gabung'   => 'planned_join_date',
        ];

        // Cari baris header pertama yang tidak kosong.
        $headerIndex = null;
        $header = null;

        foreach ($rows as $index => $row) {
            if ($this->rowIsBlank($row)) {
                continue;
            }

            $headerIndex = (int) $index;
            $header      = [];
            $col         = 0;

            foreach ($row as $cell) {
                $normalized = strtolower(trim((string) $cell));
                $normalized = preg_replace('/\s+/', '_', $normalized) ?? $normalized;

                if ($normalized !== '' && isset($aliases[$normalized])) {
                    $header[$aliases[$normalized]] = $col;
                }

                $col++;
            }

            break;
        }

        if ($header === null) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['file' => ['Berkas kosong atau header tidak ditemukan.']],
            ];
        }

        $missing = array_values(array_diff(['name', 'username', 'gender', 'group'], array_keys($header)));

        if ($missing !== []) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['file' => ['Kolom wajib tidak ditemukan: ' . implode(', ', $missing) . '.']],
            ];
        }

        $dataRows = [];

        for ($i = $headerIndex + 1; $i < count($rows); $i++) {
            if ($this->rowIsBlank($rows[$i])) {
                continue;
            }

            $dataRows[] = ['row_number' => $i + 1, 'cells' => $rows[$i]];
        }

        if ($dataRows === []) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['file' => ['Tidak ada baris data untuk diimpor.']],
            ];
        }

        if (count($dataRows) > 500) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['file' => ['Maksimal 500 baris per impor.']],
            ];
        }

        $cellValue = static function (array $cells, ?int $col): string {
            if ($col === null) {
                return '';
            }

            $value = $cells[$col] ?? '';
            $text  = is_scalar($value) ? trim((string) $value) : '';

            return XlsxReader::neutraliseFormula($text);
        };

        // Muat kelompok yang dapat dikelola aktor sekali saja.
        $groupIds = $this->scope->manageableGroupIds($actor);
        $groupRows = $groupIds === []
            ? []
            : $this->db->table('groups')->select('id, name')->whereIn('id', $groupIds)->get()->getResultArray();

        $groupsById   = [];
        $groupsByName = [];

        foreach ($groupRows as $group) {
            $groupsById[(int) $group['id']] = $group;
            $groupsByName[mb_strtolower(trim((string) $group['name']), 'UTF-8')] = $group;
        }

        // Username yang sudah ada di database (tanpa memandang kapitalisasi).
        $existingUsernames = [];

        foreach ($this->db->table('users')->select('username')->get()->getResultArray() as $existing) {
            $existingUsernames[mb_strtolower(trim((string) $existing['username']), 'UTF-8')] = true;
        }

        $seenUsernames = [];
        $errors        = [];
        $clean         = [];

        foreach ($dataRows as $item) {
            $rowNumber = (int) $item['row_number'];
            $cells     = $item['cells'];
            $prefix    = 'rows.' . $rowNumber;

            $name     = $cellValue($cells, $header['name'] ?? null);
            $username = $cellValue($cells, $header['username'] ?? null);
            $gender   = strtoupper($cellValue($cells, $header['gender'] ?? null));
            $groupRaw = $cellValue($cells, $header['group'] ?? null);
            $planned  = $header['planned_join_date'] ?? null;
            $plannedDate = $planned === null ? '' : $cellValue($cells, $planned);
            $plannedDate = $plannedDate === '' ? null : $plannedDate;

            $rowErrors = $this->validateParticipantInput([
                'username'          => $username,
                'name'              => $name,
                'gender'            => $gender,
                'group_id'          => 1, // validasi kelompok dilakukan di bawah
                'planned_join_date' => $plannedDate,
            ]);

            unset($rowErrors['group_id']);

            foreach ($rowErrors as $field => $messages) {
                $errors[$prefix . '.' . $field] = $messages;
            }

            $normalizedUsername = mb_strtolower($username, 'UTF-8');

            if ($username !== '' && isset($seenUsernames[$normalizedUsername])) {
                $errors[$prefix . '.username'] = ['Username ganda di dalam berkas.'];
            }

            if ($username !== '' && isset($existingUsernames[$normalizedUsername])) {
                $errors[$prefix . '.username'] = ['Username sudah dipakai.'];
            }

            $groupId = null;
            $group   = null;

            if ($groupRaw !== '') {
                if (ctype_digit($groupRaw)) {
                    $groupId = (int) $groupRaw;
                    $group   = $groupsById[$groupId] ?? null;
                } else {
                    $group = $groupsByName[mb_strtolower($groupRaw, 'UTF-8')] ?? null;
                }

                if ($group === null) {
                    $errors[$prefix . '.group'] = ['Kelompok tidak ditemukan atau di luar binaan.'];
                } else {
                    $groupId = (int) $group['id'];
                }
            } else {
                $errors[$prefix . '.group'] = ['Kelompok wajib dipilih.'];
            }

            if ($plannedDate !== null && ! self::isDate((string) $plannedDate)) {
                $errors[$prefix . '.planned_join_date'] = ['Tanggal bergabung harus berformat YYYY-MM-DD.'];
            }

            if ($username !== '') {
                $seenUsernames[$normalizedUsername] = true;
            }

            if ($rowErrors === [] && ! isset($errors[$prefix . '.username']) && ! isset($errors[$prefix . '.group'])
                && ! isset($errors[$prefix . '.planned_join_date']) && $groupId !== null) {
                $clean[] = [
                    'row_number'        => $rowNumber,
                    'name'              => $name,
                    'username'          => $username,
                    'gender'            => $gender,
                    'group_id'          => $groupId,
                    'planned_join_date' => $plannedDate,
                ];
            }
        }

        if ($errors !== []) {
            return [
                'ok'      => false,
                'error'   => 'VALIDATION_ERROR',
                'status'  => 422,
                'message' => 'Impor gagal; tidak ada akun yang disimpan.',
                'fields'  => $errors,
            ];
        }

        $now       = TimeService::now();
        $nowStr    = TimeService::toStorage($now);
        $expiresAt = TimeService::toStorage($now->modify(sprintf('+%d seconds', config('Auth')->tempPasswordTtlNewAccount)));
        $created   = [];

        $this->db->transBegin();

        try {
            foreach ($clean as $row) {
                $temporary = PasswordService::generateTemporary();

                $this->db->table('users')->insert([
                    'username'                 => $row['username'],
                    'name'                     => $row['name'],
                    'role'                     => 'user',
                    'gender'                   => $row['gender'],
                    'password_hash'            => PasswordService::hash($temporary),
                    'must_change_password'     => 1,
                    'temp_password_expires_at' => $expiresAt,
                    'pending_group_id'         => $row['group_id'],
                    'planned_join_date'        => $row['planned_join_date'],
                    'deactivated_at'           => null,
                    'anonymized_at'            => null,
                    'created_at'               => $nowStr,
                    'updated_at'               => $nowStr,
                ]);
                $id = (int) $this->db->insertID();

                $this->audit->log((int) $actor['id'], AuditLogger::USER_CREATED, 'user', $id, [
                    'group_id' => $row['group_id'],
                    'role'     => 'user',
                    'source'   => 'import',
                ]);

                $created[] = [
                    'row'                => $row['row_number'],
                    'user_id'            => $id,
                    'username'           => $row['username'],
                    'name'               => $row['name'],
                    'group_id'           => $row['group_id'],
                    'temporary_password' => $temporary,
                ];
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['file' => ['Impor gagal disimpan; periksa username ganda lalu coba lagi.']],
            ];
        }

        return ['ok' => true, 'created' => $created, 'count' => count($created)];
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

    private function activeSuperAdminCount(?int $excludingUserId = null): int
    {
        $builder = $this->db->table('users')
            ->where('role', 'super_admin')
            ->where('deactivated_at', null);

        if ($excludingUserId !== null) {
            $builder->where('id !=', $excludingUserId);
        }

        return $builder->countAllResults();
    }

    /**
     * BR-02: [joined, ∞) overlaps an existing membership when that row has
     * no left_date or ends on/after joined date.
     */
    private function hasOverlap(int $userId, string $joinedDate, ?int $ignoreMembershipId): bool
    {
        $builder = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->groupStart()
                ->where('left_date IS NULL', null, false)
                ->orWhere('left_date >=', $joinedDate)
            ->groupEnd();

        if ($ignoreMembershipId !== null) {
            $builder->where('id !=', $ignoreMembershipId);
        }

        return $builder->countAllResults() > 0;
    }

    /**
     * @param mixed $value
     */
    private function parsePositiveInt($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9]\d*$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    public static function isDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * @param array<int|string, mixed> $row
     */
    private function rowIsBlank(array $row): bool
    {
        foreach ($row as $cell) {
            if (is_scalar($cell) && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function usernameExists(string $username): bool
    {
        return $this->db->table('users')->where('username', $username)->countAllResults() > 0;
    }
}
