<?php

namespace App\Controllers\Api\V1;

use App\Services\DhikrService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Konten doa, Al-Ma'tsurat, dan tasbih publik (FR-QRN-03, 04).
 */
class ContentController extends BaseApiController
{
    /**
     * GET /api/v1/content/dhikr?type=&variant=&session=
     */
    public function dhikr(): ResponseInterface
    {
        return $this->respondService((new DhikrService())->list($this->request->getGet() ?? []));
    }
}
