<?php

namespace App\Controllers\Api\V1;

use App\Services\QuranService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Reader Al-Qur'an publik (FR-QRN-01, 02, 09).
 */
class QuranController extends BaseApiController
{
    /**
     * GET /api/v1/quran/surahs
     */
    public function surahs(): ResponseInterface
    {
        return $this->respondService((new QuranService())->surahs());
    }

    /**
     * GET /api/v1/quran/surahs/{id}
     */
    public function surah(string $id): ResponseInterface
    {
        return $this->respondService((new QuranService())->surah($id));
    }

    /**
     * GET /api/v1/quran/juz/{n}
     */
    public function juz(string $n): ResponseInterface
    {
        return $this->respondService((new QuranService())->juz($n));
    }
}
