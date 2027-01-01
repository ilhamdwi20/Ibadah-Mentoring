<?php

namespace App\Libraries;

use App\Models\AuthTokenModel;
use App\Models\UserModel;

/**
 * FR-AUTH-02: opaque, revocable session tokens.
 *
 * The raw token is handed to the client once; only its SHA-256 hash is stored,
 * so a database leak does not hand out live sessions.
 *
 * Lifetime rules:
 *  - idle timeout: a token unused for 14 days dies (last_used_at).
 *  - absolute lifetime: 30 days from creation, never extended.
 */
final class TokenService
{
    public const CLIENT_WEB    = 'web';
    public const CLIENT_MOBILE = 'mobile';

    private AuthTokenModel $tokens;
    private UserModel $users;

    public function __construct(?AuthTokenModel $tokens = null, ?UserModel $users = null)
    {
        $this->tokens = $tokens ?? new AuthTokenModel();
        $this->users  = $users ?? new UserModel();
    }

    /**
     * Issue a new token for a user and return the raw value.
     *
     * @return array{token: string, expires_at: string}
     */
    public function issue(int $userId, string $client): array
    {
        $auth = config('Auth');
        $now  = TimeService::now();

        $raw  = bin2hex(random_bytes(32));
        $hash = self::hash($raw);

        $expires = $now->modify(sprintf('+%d seconds', $auth->absoluteTtl));

        $this->tokens->insert([
            'user_id'      => $userId,
            'token_hash'   => $hash,
            'client'       => $client,
            'last_used_at' => TimeService::toStorage($now),
            'expires_at'   => TimeService::toStorage($expires),
            'revoked_at'   => null,
        ]);

        return [
            'token'      => $raw,
            'expires_at' => TimeService::toStorage($expires),
        ];
    }

    /**
     * Resolve a raw token to its user, or null when the token is unusable.
     *
     * @return array{user: array<string, mixed>, token: array<string, mixed>}|null
     */
    public function resolve(string $raw): ?array
    {
        if ($raw === '') {
            return null;
        }

        $row = $this->tokens->where('token_hash', self::hash($raw))->first();

        if ($row === null || $row['revoked_at'] !== null) {
            return null;
        }

        $now      = TimeService::now();
        $expires  = TimeService::fromStorage($row['expires_at']);
        $lastUsed = TimeService::fromStorage($row['last_used_at']);

        if ($now > $expires) {
            return null;
        }

        // Idle timeout: 14 days since the last use.
        if ($now->getTimestamp() - $lastUsed->getTimestamp() > config('Auth')->idleTtl) {
            return null;
        }

        $user = $this->users->find($row['user_id']);

        if ($user === null || $user['deactivated_at'] !== null) {
            return null;
        }

        return ['user' => $user, 'token' => $row];
    }

    /**
     * Refresh last_used_at so the idle clock restarts.
     */
    public function touch(int $tokenId): void
    {
        $this->tokens->update($tokenId, ['last_used_at' => TimeService::toStorage(TimeService::now())]);
    }

    /**
     * Revoke one token (logout).
     */
    public function revoke(int $tokenId): void
    {
        $this->tokens->update($tokenId, ['revoked_at' => TimeService::toStorage(TimeService::now())]);
    }

    /**
     * Revoke every live token of a user (password reset, deactivation).
     */
    public function revokeAllForUser(int $userId): void
    {
        $this->tokens->where('user_id', $userId)->where('revoked_at', null)
            ->set(['revoked_at' => TimeService::toStorage(TimeService::now())])
            ->update();
    }

    public static function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }
}
