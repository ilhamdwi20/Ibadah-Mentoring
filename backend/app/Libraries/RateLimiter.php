<?php

namespace App\Libraries;

use CodeIgniter\Cache\CacheInterface;

/**
 * SEC-09: sliding-window rate limit per key (mis. per akun untuk scan QR).
 *
 * Menyimpan daftar cap waktu Unix permintaan yang masih berada di dalam
 * jendela waktu di cache. Berbeda dengan token bucket bawaan framework,
 * jendela di sini memakai TimeService sehingga dapat diuji dengan jam beku.
 *
 * Cache yang dipakai adalah handler aplikasi (berkas di writable/cache pada
 * produksi). Kegagalan cache tidak boleh memblokir layanan, jadi bila nilai
 * yang tersimpan rusak dianggap riwayat kosong.
 */
final class RateLimiter
{
    private CacheInterface $cache;

    public function __construct(?CacheInterface $cache = null)
    {
        $this->cache = $cache ?? service('cache');
    }

    /**
     * Catat satu percobaan untuk $key.
     *
     * @return array{limited: bool, retry_after: int, remaining: int}
     */
    public function attempt(string $key, int $maxAttempts, int $windowSeconds = 60): array
    {
        $maxAttempts   = max(1, $maxAttempts);
        $windowSeconds = max(1, $windowSeconds);
        // Cache handler menolak karakter khusus seperti ":" di nama kunci.
        $cacheKey      = 'rl_' . md5($key);
        $now           = TimeService::now()->getTimestamp();
        $cutoff        = $now - $windowSeconds;

        $hits = $this->cache->get($cacheKey);

        if (! is_array($hits)) {
            $hits = [];
        }

        $recent = [];

        foreach ($hits as $hit) {
            if (is_int($hit) && $hit > $cutoff && $hit <= $now) {
                $recent[] = $hit;
            }
        }

        sort($recent);

        if (count($recent) >= $maxAttempts) {
            // Tunggu sampai cap waktu tertua keluar dari jendela.
            $retryAfter = max(1, ($recent[0] + $windowSeconds) - $now);

            return [
                'limited'     => true,
                'retry_after' => $retryAfter,
                'remaining'   => 0,
            ];
        }

        $recent[] = $now;
        $this->cache->save($cacheKey, $recent, $windowSeconds);

        return [
            'limited'     => false,
            'retry_after' => 0,
            'remaining'   => max(0, $maxAttempts - count($recent)),
        ];
    }
}
