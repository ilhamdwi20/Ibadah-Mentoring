<?php

namespace App\Libraries;

/**
 * BR-07 Token QR dan SEC-08 kerahasiaan qr_secret.
 *
 * bucket = floor(server_unix_time / 5)
 * token  = 12 karakter hex pertama HMAC-SHA256(qr_secret, "session_id:bucket")
 *
 * Server menerima bucket aktif dan bucket -1. Perbandingan memakai
 * hash_equals. Isi QR: `IHM1.<session_id>.<token>` — bukan URL, sehingga
 * hanya bisa dibaca scanner di dalam aplikasi.
 *
 * qr_secret tidak pernah dikirim ke klien (SEC-08); ia hanya hidup di server
 * dan dipakai di sini.
 */
final class QrTokenService
{
    /** Panjang satu bucket dalam detik (FR-MNT-02). */
    public const BUCKET_SECONDS = 5;

    /** Prefiks isi QR. */
    public const PREFIX = 'IHM1';

    /** Panjang token hex yang dipakai. */
    public const TOKEN_LENGTH = 12;

    /**
     * Bucket untuk waktu Unix tertentu.
     */
    public static function bucket(int $unixTime): int
    {
        return intdiv($unixTime, self::BUCKET_SECONDS);
    }

    /**
     * Token untuk bucket tertentu.
     */
    public static function tokenFor(string $qrSecret, int $sessionId, int $bucket): string
    {
        $hash = hash_hmac('sha256', $sessionId . ':' . $bucket, $qrSecret);

        return substr($hash, 0, self::TOKEN_LENGTH);
    }

    /**
     * Token aktif sekarang beserta sisa umurnya.
     *
     * @return array{token: string, bucket: int, expires_at: int, seconds_left: int}
     */
    public static function current(string $qrSecret, int $sessionId, ?int $unixTime = null): array
    {
        $now       = $unixTime ?? TimeService::now()->getTimestamp();
        $bucket    = self::bucket($now);
        $expiresAt = ($bucket + 1) * self::BUCKET_SECONDS;

        return [
            'token'       => self::tokenFor($qrSecret, $sessionId, $bucket),
            'bucket'      => $bucket,
            'expires_at'  => $expiresAt,
            'seconds_left' => max(0, $expiresAt - $now),
        ];
    }

    /**
     * Isi QR yang ditampilkan: IHM1.<session_id>.<token>.
     */
    public static function payload(string $qrSecret, int $sessionId, ?int $unixTime = null): string
    {
        $current = self::current($qrSecret, $sessionId, $unixTime);

        return sprintf('%s.%d.%s', self::PREFIX, $sessionId, $current['token']);
    }

    /**
     * Pecah isi QR menjadi session_id dan token.
     *
     * @return array{session_id: int, token: string}|null
     */
    public static function parse(string $payload): ?array
    {
        $parts = explode('.', trim($payload));

        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            return null;
        }

        if (! ctype_digit($parts[1]) || $parts[2] === '') {
            return null;
        }

        if (! ctype_xdigit($parts[2])) {
            return null;
        }

        return ['session_id' => (int) $parts[1], 'token' => $parts[2]];
    }

    /**
     * Verifikasi token terhadap bucket aktif dan bucket sebelumnya.
     *
     * Screenshot lebih dari 10 detik ditolak karena hanya dua bucket terakhir
     * (5 + 5 detik) yang diterima (FR-MNT-03).
     */
    public static function verify(string $qrSecret, int $sessionId, string $token, ?int $unixTime = null): bool
    {
        $now     = $unixTime ?? TimeService::now()->getTimestamp();
        $current = self::bucket($now);

        if ($token === '') {
            return false;
        }

        foreach ([$current, $current - 1] as $bucket) {
            if (hash_equals(self::tokenFor($qrSecret, $sessionId, $bucket), $token)) {
                return true;
            }
        }

        return false;
    }
}
