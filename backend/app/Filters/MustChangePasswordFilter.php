<?php

namespace App\Filters;

use App\Libraries\ApiResponse;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * FR-AUTH-03: while must_change_password = 1, every private endpoint except
 * /me, /auth/change-password and /auth/logout answers 403.
 *
 * Runs after AuthFilter so $request->user is already populated.
 */
class MustChangePasswordFilter implements FilterInterface
{
    /**
     * Routes that stay reachable while the flag is active.
     * Matched as suffixes of the request path.
     */
    private const ALLOWED_SUFFIXES = [
        'api/v1/me',
        'api/v1/auth/change-password',
        'api/v1/auth/logout',
        'api/v1/privacy-notice',
    ];

    public function before(RequestInterface $request, $arguments = null)
    {
        $user = $request->user ?? null;

        if ($user === null || (int) ($user['must_change_password'] ?? 0) !== 1) {
            return null;
        }

        $path = trim($request->getUri()->getPath(), '/');

        foreach (self::ALLOWED_SUFFIXES as $suffix) {
            if ($path === $suffix) {
                return null;
            }
        }

        return ApiResponse::error(
            service('response'),
            'PASSWORD_CHANGE_REQUIRED',
            'Anda harus mengganti password sebelum melanjutkan.',
            403
        );
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
