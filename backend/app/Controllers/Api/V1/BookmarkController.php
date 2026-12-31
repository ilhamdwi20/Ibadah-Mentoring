<?php

namespace App\Controllers\Api\V1;

use App\Services\BookmarkService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Bookmark dan terakhir dibaca privat (FR-QRN-06, FR-AUTH-06).
 */
class BookmarkController extends BaseApiController
{
    /**
     * GET /api/v1/bookmarks
     */
    public function index(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respondService((new BookmarkService())->list($actor));
    }

    /**
     * POST /api/v1/bookmarks
     */
    public function store(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respondService((new BookmarkService())->store($actor, $this->payload()), 201);
    }

    /**
     * DELETE /api/v1/bookmarks/{id}
     */
    public function destroy(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respondService((new BookmarkService())->destroy($actor, $id));
    }

    /**
     * PUT /api/v1/bookmarks/last-read
     */
    public function lastRead(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respondService((new BookmarkService())->lastRead($actor, $this->payload()));
    }
}
