<?php

namespace App\Controllers\Api\V1;

use App\Libraries\ApiResponse;
use App\Libraries\GroupScope;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * GET /api/v1/cycles (FR-RPT-01, YMY-01; BR-03, BR-17).
 *
 * Siklus kelompok dalam cakupan aktor:
 *  - admin / super_admin: kelompok yang dikelola (GroupScope, SEC-02);
 *  - peserta: kelompok tempat ia pernah/ sedang terdaftar, agar laporan
 *    periode lama tetap bisa ditampilkan.
 *
 * Filter group_id di luar cakupan menghasilkan daftar kosong, bukan 403,
 * mengikuti daftar sesi (SEC-02).
 */
class CyclesController extends BaseApiController
{
    public function index(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $p = $this->pagination();

        $groupIdParam = $this->request->getGet('group_id');
        $groupId      = null;

        if ($groupIdParam !== null && $groupIdParam !== '') {
            if (! ctype_digit((string) $groupIdParam) || (int) $groupIdParam <= 0) {
                return $this->fail('VALIDATION_ERROR', 'Filter group_id tidak valid.', 422, [
                    'group_id' => ['group_id harus bilangan bulat positif.'],
                ]);
            }

            $groupId = (int) $groupIdParam;
        }

        $groupIds = $this->visibleGroupIds($actor);

        if ($groupIds === [] || ($groupId !== null && ! in_array($groupId, $groupIds, true))) {
            return $this->ok([], ApiResponse::paginationMeta($p['page'], $p['per_page'], 0));
        }

        $builder = db_connect()->table('cycles c')
            ->select('c.*, g.name AS group_name')
            ->join('groups g', 'g.id = c.group_id')
            ->whereIn('c.group_id', $groupIds);

        if ($groupId !== null) {
            $builder->where('c.group_id', $groupId);
        }

        $rows = $builder
            ->orderBy('c.end_date', 'DESC')
            ->orderBy('c.group_id', 'ASC')
            ->orderBy('c.id', 'DESC')
            ->get()
            ->getResultArray();

        $items = array_map(static fn (array $row): array => [
            'id'            => (int) $row['id'],
            'group_id'      => (int) $row['group_id'],
            'group_name'    => $row['group_name'],
            'start_date'    => $row['start_date'],
            'end_date'      => $row['end_date'],
            'is_transition' => (bool) $row['is_transition'],
            'created_at'    => $row['created_at'],
            'updated_at'    => $row['updated_at'],
        ], $rows);

        $offset = ($p['page'] - 1) * $p['per_page'];

        return $this->ok(
            array_slice($items, $offset, $p['per_page']),
            ApiResponse::paginationMeta($p['page'], $p['per_page'], count($items))
        );
    }

    /**
     * @param array<string, mixed> $actor
     *
     * @return list<int>
     */
    private function visibleGroupIds(array $actor): array
    {
        $role = (string) ($actor['role'] ?? '');

        if ($role === 'admin' || $role === 'super_admin') {
            return (new GroupScope())->manageableGroupIds($actor);
        }

        $rows = db_connect()->table('group_memberships')
            ->select('group_id')
            ->where('user_id', (int) $actor['id'])
            ->get()
            ->getResultArray();

        return array_values(array_unique(array_map(static fn (array $r): int => (int) $r['group_id'], $rows)));
    }
}
