<?php

namespace Tests\Unit;

use App\Filters\SecurityHeadersFilter;
use App\Libraries\TimeService;
use App\Libraries\TokenService;
use App\Services\AuthService;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use Tests\Support\Fase1TestCase;

/**
 * Penutupan Fase 1: header keamanan (SEC-01, SEC-05), penegakan HTTPS,
 * normalisasi username pada pembatasan login (FR-AUTH-02), dan audit log
 * yang benar-benar append-only di tingkat basis data (SEC-11).
 *
 * @internal
 */
final class SecurityHardeningTest extends Fase1TestCase
{
    /**
     * IncomingRequest::isSecure() membaca service superglobals yang dipakai
     * bersama antar-test. Tanpa pemulihan, test yang mengeset HTTPS akan
     * memengaruhi test berikutnya.
     */
    private ?array $serverBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->serverBackup = service('superglobals')->getServerArray();
    }

    protected function tearDown(): void
    {
        if ($this->serverBackup !== null) {
            service('superglobals')->setServerArray($this->serverBackup);
            $this->serverBackup = null;
        }

        parent::tearDown();
    }

    private function runFilter(bool $secure): Response
    {
        $request = $this->makeRequest($secure);

        // Response baru tiap kali. service('response') adalah singleton
        // bersama antar-test, sehingga header dari test sebelumnya akan
        // terbawa kalau memakai service itu.
        $response = new Response(config('Response'));

        $result = (new SecurityHeadersFilter())->after($request, $response);

        return $result instanceof Response ? $result : $response;
    }

    private function makeRequest(bool $secure): IncomingRequest
    {
        // IncomingRequest::isSecure() membaca superglobals service, bukan
        // $_SERVER langsung, jadi nilainya harus diset di sana.
        $superglobals = service('superglobals');

        if ($secure) {
            $superglobals->setServer('HTTPS', 'on');
        } else {
            // IncomingRequest::isSecure() menganggap nilai apa pun selain null
            // dan 'off' sebagai HTTPS, termasuk string kosong. Jadi "tidak
            // aman" berarti kuncinya memang tidak ada.
            $server = $superglobals->getServerArray();
            unset($server['HTTPS'], $server['HTTP_X_FORWARDED_PROTO']);
            $superglobals->setServerArray($server);
        }

        $request = new IncomingRequest(
            new \Config\App(),
            new URI('http://example.com/'),
            null,
            new UserAgent()
        );
        $request->setMethod('GET');

        return $request;
    }

    public function testSecurityHeadersAreSetOnEveryResponse(): void
    {
        $response = $this->runFilter(false);

        // SEC-05: respons tidak boleh dibingkai atau ditebak tipenya.
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        $this->assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        $this->assertSame('none', $response->getHeaderLine('X-Permitted-Cross-Domain-Policies'));
    }

    public function testContentSecurityPolicyIsStrict(): void
    {
        $csp = $this->runFilter(false)->getHeaderLine('Content-Security-Policy');

        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("base-uri 'none'", $csp);
        // SEC-05: tanpa 'unsafe-inline' dan tanpa 'unsafe-eval'.
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
    }

    public function testHstsIsSentOverHttps(): void
    {
        $hsts = $this->runFilter(true)->getHeaderLine('Strict-Transport-Security');

        $this->assertStringContainsString('max-age=31536000', $hsts);
        $this->assertStringContainsString('includeSubDomains', $hsts);
    }

    public function testHstsIsNotSentOverPlainHttp(): void
    {
        // Mengirim HSTS lewat HTTP tidak dibaca browser, dan di dev lokal
        // justru bisa mengunci localhost.
        $this->assertSame('', $this->runFilter(false)->getHeaderLine('Strict-Transport-Security'));
    }

    public function testSecurityHeadersAreGlobalSoErrorResponsesGetThemToo(): void
    {
        $filters = config('Filters');

        $this->assertContains('securityheaders', $filters->globals['after']);
    }

    public function testProductionForcesHttps(): void
    {
        // Nilai di Config\App dipakai untuk semua lingkungan; produksi
        // menimpanya lewat konstruktor.
        $app = new \Config\App();

        if (ENVIRONMENT === 'production') {
            $this->assertTrue($app->forceGlobalSecureRequests);
        } else {
            $this->assertFalse($app->forceGlobalSecureRequests);
        }
    }

    public function testThrottleIsNotBypassedByChangingUsernameCase(): void
    {
        TimeService::freeze('2027-01-01 08:00:00');

        $this->makeUser('budi');
        $service = new AuthService();

        // Lima kegagalan dengan kapitalisasi berbeda tetap satu penghitung.
        foreach (['budi', 'Budi', 'BUDI', 'bUdI', 'budi'] as $variant) {
            $service->login($variant, 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');
        }

        $attempt = $service->login('Budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');

        $this->assertSame('TOO_MANY_ATTEMPTS', $attempt['error']);
        $this->assertSame(429, $attempt['status']);
    }

    public function testFailuresAreStoredUnderOneCanonicalUsername(): void
    {
        TimeService::freeze('2027-01-01 08:00:00');

        $this->makeUser('budi');
        $service = new AuthService();

        $service->login('Budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');

        $rows = db_connect()->table('login_attempts')->get()->getResultArray();

        $this->assertCount(1, $rows);
        $this->assertSame('budi', $rows[0]['username']);
    }

    public function testLoginStillWorksWithDifferentCase(): void
    {
        // Username tersimpan huruf kecil, pengguna mengetik huruf besar.
        $this->makeUser('budi');

        $result = (new AuthService())->login('BUDI', 'password123', TokenService::CLIENT_WEB, '10.0.0.1');

        $this->assertTrue($result['ok']);
    }

    public function testAuditLogCannotBeUpdated(): void
    {
        $this->makeUser('budi');
        (new AuthService())->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');

        $db = db_connect();
        $id = $db->table('audit_logs')->get()->getRowArray()['id'];

        $this->expectException(\Throwable::class);

        $db->table('audit_logs')->where('id', $id)->update(['action' => 'tampered']);
    }

    public function testAuditLogCannotBeDeleted(): void
    {
        $this->makeUser('budi');
        (new AuthService())->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');

        $db = db_connect();
        $id = $db->table('audit_logs')->get()->getRowArray()['id'];

        $this->expectException(\Throwable::class);

        $db->table('audit_logs')->where('id', $id)->delete();
    }

    public function testAuditLogStillAcceptsInserts(): void
    {
        // Penegakan append-only tidak boleh memblokir penulisan biasa.
        $this->makeUser('budi');
        (new AuthService())->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');

        $count = db_connect()->table('audit_logs')->countAllResults();

        $this->assertGreaterThan(0, $count);
    }
}
