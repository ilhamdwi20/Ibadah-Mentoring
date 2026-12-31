<?php

namespace App\Controllers\Api\V1;

use App\Libraries\AuditLogger;
use App\Libraries\TimeService;
use App\Libraries\TokenService;
use App\Models\UserModel;
use App\Services\AuthService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * /api/v1/auth (FR-AUTH-02, 03, 07).
 *
 * There is deliberately no register endpoint: accounts are created by admins
 * (FR-AUTH-01) or by the installer command (PRD Bab 3).
 */
class AuthController extends BaseApiController
{
    /**
     * GET /api/v1/auth/csrf
     *
     * Issues the CSRF cookie a browser client needs before its first write
     * (login included). The token is also returned in the body for clients
     * that read a header instead of a cookie.
     */
    public function csrf(): ResponseInterface
    {
        $token = bin2hex(random_bytes(32));

        $response = $this->ok(['csrf_token' => $token]);

        return $response->setCookie(
            config('Security')->cookieName,
            $token,
            0,
            '',
            '/',
            '',
            $this->cookieSecure(),
            false // the JS client must read it to echo it back in the header
        );
    }

    /**
     * POST /api/v1/auth/login
     *
     * Web clients get an HttpOnly cookie; mobile clients get a bearer token in
     * the body. The cookie is Secure, HttpOnly and SameSite=Lax (SEC-04).
     */
    public function login(): ResponseInterface
    {
        $payload  = $this->payload();
        $username = trim((string) ($payload['username'] ?? ''));
        $password = (string) ($payload['password'] ?? '');
        $client   = ($payload['client'] ?? TokenService::CLIENT_WEB) === TokenService::CLIENT_MOBILE
            ? TokenService::CLIENT_MOBILE
            : TokenService::CLIENT_WEB;

        if ($username === '' || $password === '') {
            return $this->fail('VALIDATION_ERROR', 'Username dan password wajib diisi.', 422, [
                'username' => $username === '' ? ['Username wajib diisi.'] : [],
                'password' => $password === '' ? ['Password wajib diisi.'] : [],
            ]);
        }

        $result = (new AuthService())->login($username, $password, $client, $this->clientIp());

        if (! $result['ok']) {
            $code    = $result['error'] ?? 'INVALID_CREDENTIALS';
            $message = match ($code) {
                'TOO_MANY_ATTEMPTS'     => 'Terlalu banyak percobaan masuk. Coba lagi dalam 15 menit.',
                'TEMP_PASSWORD_EXPIRED' => 'Password sementara sudah kedaluwarsa. Minta pembina mereset.',
                default                 => 'Username atau password salah.',
            };

            return $this->fail($code, $message, $result['status'] ?? 401);
        }

        $user  = $result['user'];
        $token = $result['token'];

        $response = $this->ok([
            'user'       => UserModel::present($user),
            'expires_at' => $result['expires_at'],
            // The raw token is only echoed for mobile clients, which send it
            // as a bearer header. The web client relies on the cookie.
            'token'      => $client === TokenService::CLIENT_MOBILE ? $token : null,
        ]);

        if ($client === TokenService::CLIENT_WEB) {
            $expires = TimeService::fromStorage($result['expires_at'])->getTimestamp();

            // SameSite=Lax comes from Config\Cookie::$samesite (SEC-04).
            $response = $response->setCookie(
                config('Auth')->cookieName,
                $token,
                max(0, $expires - time()),
                '',
                '/',
                '',
                $this->cookieSecure(),
                true   // httponly
            );
        }

        return $response;
    }

    /**
     * POST /api/v1/auth/logout
     *
     * Revokes the current token and clears the cookie.
     */
    public function logout(): ResponseInterface
    {
        $token = $this->token();
        $user  = $this->user();

        if ($token !== null) {
            (new TokenService())->revoke((int) $token['id']);
        }

        if ($user !== null) {
            (new AuditLogger())->log((int) $user['id'], AuditLogger::LOGOUT, 'auth', $user['username']);
        }

        $response = $this->ok(['logged_out' => true]);

        return $response->setCookie(
            config('Auth')->cookieName,
            '',
            -1,
            '',
            '/',
            '',
            $this->cookieSecure(),
            true
        );
    }

    /**
     * POST /api/v1/auth/change-password (FR-AUTH-03)
     *
     * Reachable while must_change_password = 1. On success every session is
     * revoked, so the client must log in again.
     */
    public function changePassword(): ResponseInterface
    {
        $user = $this->user();

        if ($user === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $payload = $this->payload();
        $current = (string) ($payload['current_password'] ?? '');
        $new     = (string) ($payload['new_password'] ?? '');

        if ($current === '' || $new === '') {
            return $this->fail('VALIDATION_ERROR', 'Password lama dan baru wajib diisi.', 422, [
                'current_password' => $current === '' ? ['Password lama wajib diisi.'] : [],
                'new_password'     => $new === '' ? ['Password baru wajib diisi.'] : [],
            ]);
        }

        $result = (new AuthService())->changePassword($user, $current, $new);

        if (! $result['ok']) {
            return $this->fail(
                $result['error'] ?? 'VALIDATION_ERROR',
                $result['error'] === 'INVALID_CURRENT_PASSWORD'
                    ? 'Password lama salah.'
                    : 'Password baru tidak valid.',
                $result['status'] ?? 422,
                $result['fields'] ?? []
            );
        }

        $response = $this->ok(['password_changed' => true]);

        return $response->setCookie(config('Auth')->cookieName, '', -1, '', '/', '', $this->cookieSecure(), true);
    }
}
