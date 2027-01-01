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

    /**
     * POST /api/v1/admin/privacy-notices (FR-PRV-01, BR-20)
     *
     * Super admin publishes a new notice version. A material notice makes
     * existing consents stale: users must re-consent before entering new
     * data and /me reports consents.privacy = false until they do.
     */
    public function publishPrivacyNotice(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new ConsentService())->publishPrivacyNotice($actor, $this->payload());

        if (! $result['ok']) {
            if (($result['error'] ?? '') === 'FORBIDDEN') {
                return $this->fail('FORBIDDEN', 'Hanya super admin yang dapat menerbitkan pemberitahuan privasi.', 403);
            }

            return $this->fail(
                $result['error'] ?? 'VALIDATION_ERROR',
                'Pemberitahuan privasi tidak valid.',
                $result['status'] ?? 422,
                $result['fields'] ?? []
            );
        }

        $notice = $result['notice'];

        return $this->ok([
            'version'      => $notice['version'],
            'body'         => $notice['body'],
            'is_material'  => (bool) $notice['is_material'],
            'published_at' => $notice['published_at'],
        ], [], 201);
    }
}
