<?php

namespace App\Controllers\Api\V1;

use App\Services\CalendarService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Kalender Hijriah dan pengingat puasa sunnah (FR-PRY-05..07, BR-12).
 */
class CalendarController extends BaseApiController
{
    /**
     * GET /api/v1/calendar/hijri?date=YYYY-MM-DD
     */
    public function hijri(): ResponseInterface
    {
        return $this->respondService((new CalendarService())->hijri($this->request->getGet() ?? []));
    }

    /**
     * GET /api/v1/calendar/fasting?date=YYYY-MM-DD
     */
    public function fasting(): ResponseInterface
    {
        return $this->respondService((new CalendarService())->fasting($this->request->getGet() ?? []));
    }
}
