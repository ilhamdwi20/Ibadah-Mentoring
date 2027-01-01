<?php

namespace Tests\Unit;

use App\Libraries\AuditLogger;
use App\Libraries\PasswordService;
use App\Libraries\TimeService;
use App\Libraries\TokenService;
use App\Services\AuthService;
use Tests\Support\Fase1TestCase;

/**
 * FR-AUTH-02, 03, 04, 07: login, throttling, password change and reset.
 *
 * @internal
 */
final class AuthServiceTest extends Fase1TestCase
{
    public function testSuccessfulLoginReturnsAToken(): void
    {
        $user = $this->makeUser('budi');

        $result = (new AuthService())->login('budi', 'password123', TokenService::CLIENT_WEB, '10.0.0.1');

        $this->assertTrue($result['ok']);
        $this->assertNotEmpty($result['token']);
        $this->assertSame((int) $user['id'], (int) $result['user']['id']);
    }

    public function testWrongPasswordIsRejectedAndAudited(): void
    {
        $this->makeUser('budi');

        $result = (new AuthService())->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');

        $this->assertFalse($result['ok']);
        $this->assertSame('INVALID_CREDENTIALS', $result['error']);

        $log = db_connect()->table('audit_logs')->where('action', AuditLogger::LOGIN_FAILED)->get()->getRowArray();

        $this->assertNotNull($log);
    }

    public function testSixthFailureWithinFifteenMinutesIsThrottled(): void
    {
        TimeService::freeze('2027-01-01 08:00:00');

        $this->makeUser('budi');
        $service = new AuthService();

        for ($i = 0; $i < 5; $i++) {
            $attempt = $service->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');
            $this->assertSame(401, $attempt['status']);
        }

        $sixth = $service->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');

        $this->assertFalse($sixth['ok']);
        $this->assertSame('TOO_MANY_ATTEMPTS', $sixth['error']);
        $this->assertSame(429, $sixth['status']);
    }

    public function testThrottleReleasesAfterTheWindowPasses(): void
    {
        TimeService::freeze('2027-01-01 08:00:00');

        $this->makeUser('budi');
        $service = new AuthService();

        for ($i = 0; $i < 5; $i++) {
            $service->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');
        }

        $this->assertSame(429, $service->login('budi', 'password123', TokenService::CLIENT_WEB, '10.0.0.1')['status']);

        // 16 minutes later the window has passed.
        TimeService::freeze('2027-01-01 08:16:00');

        $this->assertTrue($service->login('budi', 'password123', TokenService::CLIENT_WEB, '10.0.0.1')['ok']);
    }

    public function testSuccessfulLoginClearsPreviousFailures(): void
    {
        TimeService::freeze('2027-01-01 08:00:00');

        $this->makeUser('budi');
        $service = new AuthService();

        $service->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');
        $service->login('budi', 'password123', TokenService::CLIENT_WEB, '10.0.0.1');

        $count = db_connect()->table('login_attempts')->where('username', 'budi')->countAllResults();

        $this->assertSame(0, $count);
    }

    public function testDeactivatedAccountCannotLogIn(): void
    {
        $this->makeUser('budi', 'user', [
            'deactivated_at' => TimeService::toStorage(TimeService::now()),
        ]);

        $result = (new AuthService())->login('budi', 'password123', TokenService::CLIENT_WEB, '10.0.0.1');

        $this->assertFalse($result['ok']);
        $this->assertSame('INVALID_CREDENTIALS', $result['error']);
    }

    public function testExpiredTemporaryPasswordIsRejected(): void
    {
        TimeService::freeze('2027-01-10 00:00:00');

        $this->makeUser('budi', 'user', [
            'must_change_password'     => 1,
            'temp_password_expires_at' => '2027-01-09 00:00:00',
        ]);

        $result = (new AuthService())->login('budi', 'password123', TokenService::CLIENT_WEB, '10.0.0.1');

        $this->assertFalse($result['ok']);
        $this->assertSame('TEMP_PASSWORD_EXPIRED', $result['error']);
    }

    public function testChangePasswordClearsTheFlagAndRevokesOtherSessions(): void
    {
        $user = $this->makeUser('budi', 'user', ['must_change_password' => 1]);

        $tokens  = new TokenService();
        $service = new AuthService();
        $issued  = $tokens->issue((int) $user['id'], TokenService::CLIENT_WEB);

        $result = $service->changePassword($user, 'password123', 'new-password-123');

        $this->assertTrue($result['ok']);

        $refreshed = db_connect()->table('users')->where('id', (int) $user['id'])->get()->getRowArray();

        $this->assertSame(0, (int) $refreshed['must_change_password']);
        $this->assertNull($refreshed['temp_password_expires_at']);
        $this->assertNull($tokens->resolve($issued['token']));
        $this->assertTrue(PasswordService::verify('new-password-123', $refreshed['password_hash']));
    }

    public function testChangePasswordRejectsShortPassword(): void
    {
        $user = $this->makeUser('budi');

        $result = (new AuthService())->changePassword($user, 'password123', 'short');

        $this->assertFalse($result['ok']);
        $this->assertSame('VALIDATION_ERROR', $result['error']);
        $this->assertArrayHasKey('password', $result['fields']);
    }

    public function testChangePasswordRequiresTheCurrentPassword(): void
    {
        $user = $this->makeUser('budi');

        $result = (new AuthService())->changePassword($user, 'not-my-password', 'new-password-123');

        $this->assertFalse($result['ok']);
        $this->assertSame('INVALID_CURRENT_PASSWORD', $result['error']);
    }

    public function testChangePasswordRejectsReusingTheSamePassword(): void
    {
        $user = $this->makeUser('budi');

        $result = (new AuthService())->changePassword($user, 'password123', 'password123');

        $this->assertFalse($result['ok']);
        $this->assertSame('PASSWORD_UNCHANGED', $result['error']);
    }

    public function testResetPasswordIssuesATwelveCharTemporaryPasswordValidFor24Hours(): void
    {
        TimeService::freeze('2027-01-01 10:00:00');

        $target = $this->makeUser('budi');

        $temporary = (new AuthService())->resetPassword($target, null);

        $this->assertGreaterThanOrEqual(12, strlen($temporary));

        $refreshed = db_connect()->table('users')->where('id', (int) $target['id'])->get()->getRowArray();

        $this->assertSame(1, (int) $refreshed['must_change_password']);
        $this->assertSame('2027-01-02 10:00:00', $refreshed['temp_password_expires_at']);
        $this->assertTrue(PasswordService::verify($temporary, $refreshed['password_hash']));
    }

    public function testResetPasswordRevokesOldTokens(): void
    {
        $target = $this->makeUser('budi');

        $tokens = new TokenService();
        $issued = $tokens->issue((int) $target['id'], TokenService::CLIENT_WEB);

        (new AuthService())->resetPassword($target, null);

        $this->assertNull($tokens->resolve($issued['token']));
    }
}
