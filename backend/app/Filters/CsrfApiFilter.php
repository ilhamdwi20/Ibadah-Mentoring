<?php

namespace App\Filters;

use App\Libraries\ApiResponse;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * SEC-04: the web client sends a CSRF token on every write request.
 *
 * Mobile clients authenticate with a Bearer token and are exempt: a browser
 * never attaches that header automatically, so it is not forgeable by a
 * cross-site form post.
 *
 * The token is read from the ``X-CSRF-TOKEN`` header (or the configured token
 * name) and compared with the value in the ``ihm_csrf`` cookie.
 */
class CsrfApiFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $method = strtoupper($request->getMethod());

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }

        // Bearer-token clients are not cookie-authenticated, so CSRF does not apply.
        if (AuthFilter::extractTokenFromHeader($request) !== null) {
            return null;
        }

        $security = config('Security');

        $cookie = $request->getCookie($security->cookieName);

        if (! is_string($cookie) || $cookie === '') {
            return ApiResponse::error(
                service('response'),
                'CSRF_TOKEN_MISSING',
                'Token keamanan tidak ditemukan. Muat ulang halaman.',
                403
            );
        }

        $sent = $request->getHeaderLine($security->headerName);

        if ($sent === '') {
            $sent = (string) ($request->getJSON(true)[$security->tokenName] ?? $request->getPost($security->tokenName) ?? '');
        }

        if ($sent === '' || ! hash_equals($cookie, $sent)) {
            return ApiResponse::error(
                service('response'),
                'CSRF_TOKEN_INVALID',
                'Token keamanan tidak valid. Muat ulang halaman.',
                403
            );
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
