<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * SEC-01 dan SEC-05: header keamanan untuk semua respons.
 *
 * Filter bawaan CI4 (SecureHeaders) tidak mengirim HSTS dan tidak menempelkan
 * Content-Security-Policy, jadi keduanya ditambahkan di sini.
 *
 * CSP sengaja ketat: `default-src 'none'` untuk API karena responsnya JSON,
 * bukan HTML. Frontend dilayani terpisah (Vite/CDN) dan punya CSP sendiri,
 * sehingga `'unsafe-inline'` tidak diperlukan di sini.
 */
class SecurityHeadersFilter implements FilterInterface
{
    /**
     * Header yang dipasang di setiap respons.
     *
     * @var array<string, string>
     */
    private const HEADERS = [
        'X-Content-Type-Options'           => 'nosniff',
        'X-Frame-Options'                  => 'DENY',
        'X-Permitted-Cross-Domain-Policies' => 'none',
        'Referrer-Policy'                  => 'no-referrer',
        'Cross-Origin-Opener-Policy'       => 'same-origin',
        'Cross-Origin-Resource-Policy'     => 'same-origin',
        'Permissions-Policy'               => 'geolocation=(), microphone=(), camera=()',
    ];

    /**
     * CSP untuk respons JSON API.
     *
     * `frame-ancestors 'none'` mencegah halaman lain membingkai respons ini
     * (clickjacking), `base-uri 'none'` mencegah penyisipan <base>.
     */
    private const CSP = "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'";

    public function before(RequestInterface $request, $arguments = null)
    {
        // CI4 berhenti di filter "before" begitu ada yang mengembalikan
        // respons (401 dari AuthFilter, 403 dari RoleFilter, dan seterusnya)
        // dan melewati seluruh filter "after". Karena itu header dipasang di
        // sini juga supaya respons galat pun tetap terlindungi.
        $this->apply(service('response'), $request);

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $this->apply($response, $request);

        return $response;
    }

    private function apply(ResponseInterface $response, RequestInterface $request): void
    {
        foreach (self::HEADERS as $name => $value) {
            $response->setHeader($name, $value);
        }

        $response->setHeader('Content-Security-Policy', self::CSP);

        // Jangan bocorkan versi PHP ke klien.
        $response->removeHeader('X-Powered-By');

        // SEC-01: HSTS hanya bermakna di atas HTTPS.
        if (self::isSecure($request)) {
            $response->setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
    }

    /**
     * `X-Powered-By` ditambahkan PHP sendiri saat mengirim respons, bukan
     * oleh CI4, sehingga removeHeader() di atas tidak cukup. Satu-satunya
     * cara yang andal adalah mematikan expose_php di php.ini. Filter ini
     * mengingatkan saat pengaturan itu masih aktif.
     */
    public static function exposePhpIsOn(): bool
    {
        return filter_var(ini_get('expose_php'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Apakah koneksi HTTPS?
     *
     * `isSecure()` hanya ada pada IncomingRequest, sedangkan tanda tangan
     * filter memakai RequestInterface. Di produksi objeknya selalu
     * IncomingRequest, jadi memanggil isSecure() di situ juga menghormati
     * X-Forwarded-Proto dari proxy tepercaya. Untuk objek lain dipakai
     * pemeriksaan superglobal sebagai cadangan.
     */
    private static function isSecure(RequestInterface $request): bool
    {
        if ($request instanceof IncomingRequest) {
            return $request->isSecure();
        }

        $https = $_SERVER['HTTPS'] ?? null;

        return is_string($https) && strtolower($https) !== 'off';
    }
}
