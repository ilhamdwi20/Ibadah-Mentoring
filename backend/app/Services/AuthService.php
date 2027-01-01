<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\PasswordService;
use App\Libraries\TimeService;
use App\Libraries\TokenService;
use App\Models\UserModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Authentication and account state transitions (FR-AUTH-02, 03, 07).
 */
final class AuthService
{
    private UserModel $users;
    private TokenService $tokens;
    private AuditLogger $audit;
    private BaseConnection $db;

    public function __construct(
        ?UserModel $users = null,
        ?TokenService $tokens = null,
        ?AuditLogger $audit = null,
        ?BaseConnection $db = null
    ) {
        $this->users  = $users ?? new UserModel();
        $this->tokens = $tokens ?? new TokenService();
        $this->audit  = $audit ?? new AuditLogger();
        $this->db     = $db ?? db_connect();
    }

    /**
     * Attempt a login.
     *
     * @return array{ok: bool, error?: string, status?: int, user?: array<string, mixed>, token?: string, expires_at?: string}
     */
    public function login(string $username, string $password, string $client, string $ip): array
    {
        $auth = config('Auth');

        if ($this->isThrottled($username, $ip)) {
            $this->audit->log(null, AuditLogger::LOGIN_FAILED, 'auth', $username, ['reason' => 'throttled']);

            return ['ok' => false, 'error' => 'TOO_MANY_ATTEMPTS', 'status' => 429];
        }

        $user = $this->users->findByUsername($username);

        // A deactivated account cannot log in (FR-AUTH-08).
        $valid = $user !== null
            && $user['deactivated_at'] === null
            && PasswordService::verify($password, $user['password_hash']);

        if (! $valid) {
            $this->recordFailure($username, $ip);

            $this->audit->log(
                $user === null ? null : (int) $user['id'],
                AuditLogger::LOGIN_FAILED,
                'auth',
                $username,
                ['reason' => 'invalid_credentials']
            );

            return ['ok' => false, 'error' => 'INVALID_CREDENTIALS', 'status' => 401];
        }

        // A temporary password past its expiry is rejected (FR-AUTH-07).
        if ($user['must_change_password'] === 1 && $this->isTempPasswordExpired($user)) {
            $this->recordFailure($username, $ip);

            return ['ok' => false, 'error' => 'TEMP_PASSWORD_EXPIRED', 'status' => 401];
        }

        // Transparent upgrade of the hash when the algorithm setting changes.
        if (PasswordService::needsRehash($user['password_hash'])) {
            $this->users->update((int) $user['id'], [
                'password_hash' => PasswordService::hash($password),
            ]);
        }

        $issued = $this->tokens->issue((int) $user['id'], $client);

        $this->clearFailures($username, $ip);

        $this->audit->log((int) $user['id'], AuditLogger::LOGIN_SUCCESS, 'auth', $username, ['client' => $client]);

        return [
            'ok'         => true,
            'user'       => $user,
            'token'      => $issued['token'],
            'expires_at' => $issued['expires_at'],
        ];
    }

    /**
     * FR-AUTH-03: replace the temporary password with a user-chosen one.
     *
     * @return array{ok: bool, error?: string, fields?: array<string, list<string>>, status?: int}
     */
    public function changePassword(array $user, string $current, string $new): array
    {
        if (! PasswordService::verify($current, $user['password_hash'])) {
            return ['ok' => false, 'error' => 'INVALID_CURRENT_PASSWORD', 'status' => 422];
        }

        $errors = PasswordService::validateNewPassword($new);

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => ['password' => $errors]];
        }

        if (PasswordService::verify($new, $user['password_hash'])) {
            return [
                'ok'     => false,
                'error'  => 'PASSWORD_UNCHANGED',
                'status' => 422,
                'fields' => ['password' => ['Password baru tidak boleh sama dengan password lama.']],
            ];
        }

        $this->users->update((int) $user['id'], [
            'password_hash'            => PasswordService::hash($new),
            'must_change_password'     => 0,
            'temp_password_expires_at' => null,
        ]);

        // Every other live session dies when the password changes.
        $this->tokens->revokeAllForUser((int) $user['id']);

        $this->audit->log((int) $user['id'], AuditLogger::PASSWORD_CHANGED, 'user', (int) $user['id']);

        return ['ok' => true];
    }

    /**
     * FR-AUTH-04/07: an admin resets a participant's password.
     *
     * Returns the temporary password, which is shown to the admin only once.
     */
    public function resetPassword(array $target, ?int $actorId): string
    {
        $temporary = PasswordService::generateTemporary();

        $now = TimeService::now();
        $expires = $now->modify(sprintf('+%d seconds', config('Auth')->tempPasswordTtlReset));

        $this->users->update((int) $target['id'], [
            'password_hash'            => PasswordService::hash($temporary),
            'must_change_password'     => 1,
            'temp_password_expires_at' => TimeService::toStorage($expires),
        ]);

        $this->tokens->revokeAllForUser((int) $target['id']);

        $this->audit->log($actorId, AuditLogger::PASSWORD_RESET, 'user', (int) $target['id']);

        return $temporary;
    }

    private function isTempPasswordExpired(array $user): bool
    {
        $expires = $user['temp_password_expires_at'] ?? null;

        if ($expires === null || $expires === '') {
            return false;
        }

        return TimeService::now() > TimeService::fromStorage($expires);
    }

    /**
     * FR-AUTH-02: 5 failures in 15 minutes per account, 100 per IP.
     *
     * Username dibandingkan tanpa memandang huruf besar kecil, dan
     * `login_attempts.username` menyimpan bentuk yang sudah dinormalkan.
     * Tanpa ini, penyerang bisa mengacak kapitalisasi ("budi", "Budi",
     * "BUDI") untuk mendapat penghitung baru dan melewati pembatasan.
     */
    public function isThrottled(string $username, string $ip): bool
    {
        $auth = config('Auth');
        $since = TimeService::toStorage(
            TimeService::now()->modify(sprintf('-%d seconds', $auth->loginWindow))
        );

        $byAccount = $this->db->table('login_attempts')
            ->where('username', self::normaliseUsername($username))
            ->where('created_at >', $since)
            ->countAllResults();

        if ($byAccount >= $auth->loginMaxAttempts) {
            return true;
        }

        $byIp = $this->db->table('login_attempts')
            ->where('ip', $ip)
            ->where('created_at >', $since)
            ->countAllResults();

        return $byIp >= $auth->loginMaxAttemptsPerIp;
    }

    public function recordFailure(string $username, string $ip): void
    {
        $now = TimeService::toStorage(TimeService::now());

        $this->db->table('login_attempts')->insert([
            'username'   => self::normaliseUsername($username),
            'ip'         => $ip,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function clearFailures(string $username, string $ip): void
    {
        // Hanya kegagalan akun yang berhasil masuk yang dihapus. Menghapus
        // seluruh baris berdasarkan IP akan mereset penghitung akun lain di
        // balik NAT yang sama dan membuka jalan bagi penebakan password
        // (FR-AUTH-02: batas 5 per akun dan 100 per IP dihitung terpisah).
        $this->db->table('login_attempts')
            ->where('username', self::normaliseUsername($username))
            ->delete();
    }

    /**
     * Bentuk kanonik username untuk pencatatan percobaan login.
     */
    public static function normaliseUsername(string $username): string
    {
        return mb_strtolower(trim($username), 'UTF-8');
    }
}
