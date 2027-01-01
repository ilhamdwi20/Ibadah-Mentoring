<?php

namespace App\Filters;

use App\Libraries\ApiResponse;
use App\Libraries\TokenService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Authentication filter (FR-AUTH-02, SEC-02).
 *
 * The identity comes from the token itself, never from a request parameter.
 *  - web client: HttpOnly cookie ``ihm_session``
 *  - mobile client: ``Authorization: Bearer <token>``
 *
 * On success the resolved user and token rows are attached to the request so
 * downstream controllers and filters can read them via
 * ``$request->user`` / ``$request->authToken``.
 */
class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $raw = self::extractToken($request);

        if ($raw === null) {
            return ApiResponse::error(
                service('response'),
                'UNAUTHENTICATED',
                'Sesi tidak ditemukan. Silakan masuk kembali.',
                401
            );
        }

        $resolved = (new TokenService())->resolve($raw);

        if ($resolved === null) {
            return ApiResponse::error(
                service('response'),
                'UNAUTHENTICATED',
                'Sesi tidak valid atau sudah berakhir.',
                401
            );
        }

        $request->user      = $resolved['user'];
        $request->authToken = $resolved['token'];

        // Idle clock restarts only on a successful authenticated request.
        (new TokenService())->touch((int) $resolved['token']['id']);

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Private responses must never be stored by a cache or service worker.
        return $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /**
     * Read the raw token from the bearer header first, then the cookie.
     */
    public static function extractToken(RequestInterface $request): ?string
    {
        $raw = self::extractTokenFromHeader($request);

        if ($raw !== null) {
            return $raw;
        }

        $cookie = $request->getCookie(config('Auth')->cookieName);

        return is_string($cookie) && $cookie !== '' ? $cookie : null;
    }

    /**
     * The bearer token only, ignoring cookies. Used to tell a mobile client
     * (exempt from CSRF) from a cookie-authenticated web client.
     */
    public static function extractTokenFromHeader(RequestInterface $request): ?string
    {
        $header = $request->getHeaderLine(config('Auth')->bearerHeader);

        if ($header !== '' && stripos($header, 'Bearer ') === 0) {
            $raw = trim(substr($header, 7));

            if ($raw !== '') {
                return $raw;
            }
        }

        return null;
    }
}
