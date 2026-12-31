<?php

namespace App\Controllers\Api\V1;

use App\Services\YaumiyahHalanganService;
use App\Services\YaumiyahLogService;
use App\Services\YaumiyahSummaryService;
use App\Services\YaumiyahTargetService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Yaumiyah sisi peserta (FR-YMY-01..09; BR-04, BR-05, BR-06, BR-16, BR-21).
 *
 * Semua endpoint hanya untuk data milik peserta sendiri. Tidak ada endpoint
 * pembina ke log harian, target, atau halangan peserta (FR-YMY-04).
 */
class YaumiyahController extends BaseApiController
{
    /**
     * GET /api/v1/yaumiyah/targets
     */
    public function targets(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahTargetService())->get($actor));
    }

    /**
     * PUT /api/v1/yaumiyah/targets
     */
    public function updateTargets(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahTargetService())->update($actor, $this->payload()));
    }

    /**
     * GET /api/v1/yaumiyah/logs
     */
    public function logs(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahLogService())->listLogs($actor, $this->request->getGet() ?? []));
    }

    /**
     * PATCH /api/v1/yaumiyah/logs/{date}
     */
    public function patchLog(string $date): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahLogService())->patchLog($actor, $date, $this->payload()));
    }

    /**
     * POST /api/v1/yaumiyah/tilawah
     */
    public function addTilawah(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new YaumiyahLogService())->addTilawah($actor, $this->payload());

        if (! $result['ok']) {
            return $this->respond($result);
        }

        $status = (int) ($result['status'] ?? 201);

        return $this->ok($result['data'], ['replay' => (bool) ($result['replay'] ?? false)], $status);
    }

    /**
     * DELETE /api/v1/yaumiyah/tilawah/{id}
     */
    public function deleteTilawah(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahLogService())->deleteTilawah($actor, $id));
    }

    /**
     * GET /api/v1/yaumiyah/halangan
     */
    public function halanganIndex(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahHalanganService())->list($actor));
    }

    /**
     * POST /api/v1/yaumiyah/halangan
     */
    public function halanganCreate(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahHalanganService())->create($actor, $this->payload()), 201);
    }

    /**
     * PATCH /api/v1/yaumiyah/halangan/{id}
     */
    public function halanganUpdate(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahHalanganService())->update($actor, $id, $this->payload()));
    }

    /**
     * DELETE /api/v1/yaumiyah/halangan/{id}
     */
    public function halanganDelete(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahHalanganService())->delete($actor, $id));
    }

    /**
     * GET /api/v1/yaumiyah/summary
     */
    public function summary(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahSummaryService())->summary($actor, $this->request->getGet() ?? []));
    }

    /**
     * GET /api/v1/yaumiyah/stats
     */
    public function stats(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respond((new YaumiyahSummaryService())->stats($actor));
    }

    /**
     * @param array<string, mixed> $result
     */
    private function respond(array $result, int $successStatus = 200): ResponseInterface
    {
        if (! $result['ok']) {
            return $this->fail(
                $result['error'] ?? 'ERROR',
                $result['message'] ?? 'Permintaan tidak dapat diproses.',
                (int) ($result['status'] ?? 400),
                $result['fields'] ?? [],
                $result['data'] ?? null
            );
        }

        return $this->ok($result['data'] ?? null, $result['meta'] ?? [], (int) ($result['status'] ?? $successStatus));
    }
}
