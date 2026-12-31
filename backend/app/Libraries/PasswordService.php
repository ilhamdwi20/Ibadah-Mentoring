<?php

namespace App\Libraries;

/**
 * Password hashing and temporary-password generation (FR-AUTH-07).
 *
 * Argon2id is used when the runtime supports it, bcrypt otherwise.
 * A generated temporary password is at least 12 characters and is shown once.
 */
final class PasswordService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    public static function algorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public static function hash(string $plain): string
    {
        return password_hash($plain, self::algorithm());
    }

    public static function verify(string $plain, string $hash): bool
    {
        return $hash !== '' && password_verify($plain, $hash);
    }

    /**
     * True when the stored hash should be re-created with the current algorithm.
     */
    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm());
    }

    /**
     * Generate a temporary password, shown once to the admin.
     *
     * Avoids characters that are easy to confuse when read aloud
     * (0/O, 1/l/I) because the admin reads it to the participant.
     */
    public static function generateTemporary(int $length = 12): string
    {
        $length = max($length, config('Auth')->tempPasswordLength);
        $alphabet = self::ALPHABET;
        $max = strlen($alphabet) - 1;
        $out = '';

        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }

        return $out;
    }

    /**
     * FR-AUTH-07: a user-chosen password is at least 8 characters.
     *
     * @return list<string> validation errors, empty when valid
     */
    public static function validateNewPassword(string $plain): array
    {
        $errors = [];
        $min = config('Auth')->minPasswordLength;

        if (mb_strlen($plain) < $min) {
            $errors[] = sprintf('Password minimal %d karakter.', $min);
        }

        if (mb_strlen($plain) > 200) {
            $errors[] = 'Password maksimal 200 karakter.';
        }

        return $errors;
    }
}
