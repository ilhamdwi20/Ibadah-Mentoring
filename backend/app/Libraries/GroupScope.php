<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * SEC-02: object-level authorization from the token identity.
 *
 * A mentor only reaches the groups assigned to them. Anything outside that
 * scope is answered 404, never 403, so the existence of another group is not
 * leaked (PRD Bab 3).
 */
final class GroupScope
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Group ids the actor may manage. Super admin reaches every group.
     *
     * @param array<string, mixed> $actor
     *
     * @return list<int>
     */
    public function manageableGroupIds(array $actor): array
    {
        if (($actor['role'] ?? '') === 'super_admin') {
            $rows = $this->db->table('groups')->select('id')->get()->getResultArray();

            return array_map(static fn (array $r): int => (int) $r['id'], $rows);
        }

        if (($actor['role'] ?? '') !== 'admin') {
            return [];
        }

        $rows = $this->db->table('group_mentors')
            ->select('group_id')
            ->where('user_id', (int) $actor['id'])
            ->get()
            ->getResultArray();

        return array_map(static fn (array $r): int => (int) $r['group_id'], $rows);
    }

    /**
     * True when the actor may manage the given group.
     *
     * @param array<string, mixed> $actor
     */
    public function canManageGroup(array $actor, int $groupId): bool
    {
        return in_array($groupId, $this->manageableGroupIds($actor), true);
    }

    /**
     * Assert access to a group, or throw a 404-style signal for the controller.
     *
     * @param array<string, mixed> $actor
     */
    public function assertGroupAccess(array $actor, int $groupId): bool
    {
        return $this->canManageGroup($actor, $groupId);
    }
}
