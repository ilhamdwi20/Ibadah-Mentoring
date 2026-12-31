<?php

namespace App\Controllers\Api\V1;

use App\Services\ConsentService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Public endpoints that need no authentication.
 */
class MetaController extends BaseApiController
{
    /**
     * GET /api/v1/meta/version (FR-QRN-05)
     *
     * Reports the published content versions so a client can decide whether to
     * re-download its IndexedDB datasets.
     */
    public function version(): ResponseInterface
    {
        $rows = db_connect()->table('content_versions')
            ->select('dataset, version, checksum, published_at')
            ->where('published_at IS NOT NULL', null, false)
            ->orderBy('dataset', 'ASC')
            ->get()
            ->getResultArray();

        $datasets = [];

        foreach ($rows as $row) {
            $datasets[$row['dataset']] = [
                'version'      => $row['version'],
                'checksum'     => $row['checksum'],
                'published_at' => $row['published_at'],
            ];
        }

        return $this->ok([
            'api_version' => 'v1',
            'datasets'    => $datasets === [] ? new \stdClass() : $datasets,
        ]);
    }

    /**
     * GET /api/v1/privacy-notice (FR-PRV-01)
     *
     * The currently published privacy notice. Guests may read it: an account
     * must be able to read the notice before it can accept it.
     */
    public function privacyNotice(): ResponseInterface
    {
        $notice = (new ConsentService())->currentPrivacyNotice();

        if ($notice === null) {
            return $this->ok([
                'version'         => null,
                'body'            => null,
                'is_material'     => false,
                'published_at'    => null,
            ]);
        }

        return $this->ok([
            'version'      => $notice['version'],
            'body'         => $notice['body'],
            'is_material'  => (bool) $notice['is_material'],
            'published_at' => $notice['published_at'],
        ]);
    }
}
