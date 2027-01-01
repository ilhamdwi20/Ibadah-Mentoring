<?php

namespace App\Controllers\Api\V1;

use App\Services\PrayerScheduleService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Jadwal sholat publik (FR-PRY-01..03, PRD Bab 9).
 */
class PrayerController extends BaseApiController
{
    /**
     * GET /api/v1/cities?province=
     */
    public function cities(): ResponseInterface
    {
        $service = new PrayerScheduleService();

        return $this->respondService($service->cities($this->request->getGet() ?? []));
    }

    /**
     * GET /api/v1/prayer-schedules?city=KODE&month=YYYY-MM
     */
    public function schedules(): ResponseInterface
    {
        $service = new PrayerScheduleService();

        return $this->respondService($service->schedule($this->request->getGet() ?? []));
    }
}
