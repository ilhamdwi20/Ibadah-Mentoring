<?php

namespace App\Filters;

use App\Libraries\ApiResponse;
use App\Services\ConsentService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * FR-PRV-01 / BR-20: setelah pemberitahuan privasi berubah secara material,
 * peserta harus menyetujui ulang sebelum memasukkan data baru. Respons
 * baca tetap boleh; hanya metode tulis data pribadi yang ditahan.
 *
 * Runs after AuthFilter so $request->user is already populated.
 */
class PrivacyConsentFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $user = $request->user ?? null;

        if ($user === null || ($user['role'] ?? '') !== 'user') {
            return null;
        }

        $method = strtoupper($request->getMethod());

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }

        $path = trim($request->getUri()->getPath(), '/');

        if (str_starts_with($path, 'api/v1/auth/')
            || $path === 'api/v1/me/consents'
            || str_starts_with($path, 'api/v1/me/consents/')) {
            return null;
        }

        $consents = new ConsentService();
        $active   = $consents->active((int) $user['id'], 'privacy');

        // Akun yang belum pernah memberi persetujuan ditangani oleh aturan
        // keanggotaan (bukan peserta). Yang ditahan di sini adalah peserta
        // yang persetujuannya sudah basi karena pemberitahuan material baru.
        if ($active === null || $consents->privacyConsentIsCurrent($active)) {
            return null;
        }

        return ApiResponse::error(
            service('response'),
            'PRIVACY_CONSENT_REQUIRED',
            'Pemberitahuan privasi telah diperbarui. Setujui ulang sebelum memasukkan data baru.',
            403
        );
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
