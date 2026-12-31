<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\YaumiyahReportExportService;
use App\Services\YaumiyahReportService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Laporan yaumiyah pembina (FR-RPT-01/02/03/06; BR-11, BR-18, BR-19).
 *
 * GET /api/v1/mentoring/reports/yaumiyah?format=json|xlsx|pdf
 * Hanya periode Final. Ekspor hanya lewat endpoint terautentikasi ini.
 */
class YaumiyahReportController extends BaseApiController
{
    public function report(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $groupId     = (int) ($this->request->getGet('group_id') ?? 0);
        $periodType  = (string) ($this->request->getGet('period_type') ?? 'monthly');
        $periodStart = (string) ($this->request->getGet('period_start') ?? '');
        $periodEnd   = (string) ($this->request->getGet('period_end') ?? '');
        $format      = strtolower((string) ($this->request->getGet('format') ?? 'json'));

        if ($periodStart === '' || $periodEnd === '') {
            return $this->fail('VALIDATION_ERROR', 'period_start dan period_end wajib diisi.', 422, [
                'period_start' => ['period_start wajib diisi.'],
                'period_end'   => ['period_end wajib diisi.'],
            ]);
        }

        if (! in_array($format, ['json', 'xlsx', 'pdf'], true)) {
            return $this->fail('VALIDATION_ERROR', 'format harus json, xlsx, atau pdf.', 422, [
                'format' => ['format harus json, xlsx, atau pdf.'],
            ]);
        }

        if ($format === 'json') {
            $result = (new YaumiyahReportService())->build(
                $actor,
                $groupId,
                $periodType,
                $periodStart,
                $periodEnd
            );

            if (! $result['ok']) {
                return $this->fail(
                    $result['error'],
                    $this->messageFor($result['error']),
                    $result['status'],
                    $result['fields'] ?? []
                );
            }

            return $this->ok($result['report']);
        }

        $result = (new YaumiyahReportExportService())->export(
            $actor,
            $groupId,
            $periodType,
            $periodStart,
            $periodEnd,
            $format
        );

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        $this->response->setHeader('Content-Type', $result['content_type']);
        $this->response->setHeader('Content-Disposition', 'attachment; filename="' . $result['filename'] . '"');
        $this->response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $this->response->setHeader('Pragma', 'no-cache');
        $this->response->setBody($result['binary']);

        return $this->response;
    }

    private function messageFor(string $code): string
    {
        return match ($code) {
            'NOT_FOUND'        => 'Sumber daya tidak ditemukan.',
            'VALIDATION_ERROR' => 'Data tidak valid.',
            'PERIOD_NOT_FINAL' => 'Laporan yaumiyah hanya tersedia untuk periode Final.',
            default            => 'Permintaan tidak dapat diproses.',
        };
    }
}
