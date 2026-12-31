<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Small JSON HTTP client for import/sync commands and server-side provider
 * caching (EQuran.id, AlQuran.cloud).
 *
 * The PWA never hotlinks these providers at runtime: data is imported or
 * cached through this client while the server talks to them. Tests replace
 * this class with an anonymous subclass so no real network call is made.
 */
class JsonHttpClient
{
    public function __construct(private readonly int $timeoutSeconds = 20)
    {
    }

    /**
     * GET a JSON document and return the decoded associative array.
     *
     * @param array<string, mixed> $query
     *
     * @throws RuntimeException when the request fails or the body is not JSON
     *
     * @return array<string, mixed>
     */
    public function get(string $url, array $query = []): array
    {
        $full = $url;

        if ($query !== []) {
            $full .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        $body = $this->fetch($full);

        if ($body === '') {
            throw new RuntimeException('Respons penyedia kosong.');
        }

        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Respons penyedia bukan JSON yang valid.');
        }

        return $decoded;
    }

    protected function fetch(string $url): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);

            if ($ch === false) {
                throw new RuntimeException('Tidak dapat menyiapkan permintaan HTTP.');
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
                CURLOPT_TIMEOUT        => $this->timeoutSeconds,
                CURLOPT_USERAGENT      => 'IbadahMentoring/1.0 (server import)',
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            ]);

            $body   = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error  = curl_error($ch);
            curl_close($ch);

            if (! is_string($body) || $status < 200 || $status >= 300) {
                throw new RuntimeException(sprintf('Permintaan HTTP gagal (status %d): %s', $status, $error));
            }

            return $body;
        }

        $context = stream_context_create([
            'http' => [
                'timeout'       => $this->timeoutSeconds,
                'ignore_errors' => true,
                'user_agent'    => 'IbadahMentoring/1.0 (server import)',
                'header'        => "Accept: application/json\r\n",
            ],
        ]);

        $body = @file_get_contents($url, false, $context);

        if (! is_string($body) || $body === '') {
            throw new RuntimeException('Permintaan HTTP gagal.');
        }

        return $body;
    }
}
