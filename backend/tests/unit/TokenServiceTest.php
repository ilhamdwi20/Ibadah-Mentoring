<?php

namespace Tests\Unit;

use App\Libraries\TimeService;
use App\Libraries\TokenService;
use Tests\Support\Fase1TestCase;

/**
 * FR-AUTH-02: token issue, resolve, idle timeout, absolute lifetime, revoke.
 *
 * @internal
 */
final class TokenServiceTest extends Fase1TestCase
{
    public function testIssuedTokenResolvesToItsUser(): void
    {
        $user = $this->makeUser('budi');

        $service = new TokenService();
        $issued  = $service->issue((int) $user['id'], TokenService::CLIENT_WEB);

        $resolved = $service->resolve($issued['token']);

        $this->assertNotNull($resolved);
        $this->assertSame((int) $user['id'], (int) $resolved['user']['id']);
    }

    public function testRawTokenIsNeverStored(): void
    {
        $user = $this->makeUser('budi');

        $service = new TokenService();
        $issued  = $service->issue((int) $user['id'], TokenService::CLIENT_MOBILE);

        $row = db_connect()->table('auth_tokens')->where('user_id', (int) $user['id'])->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertNotSame($issued['token'], $row['token_hash']);
        $this->assertSame(hash('sha256', $issued['token']), $row['token_hash']);
    }

    public function testTokenDiesAfterFourteenDaysOfIdle(): void
    {
        TimeService::freeze('2027-01-01 00:00:00');

        $user = $this->makeUser('budi');

        $service = new TokenService();
        $issued  = $service->issue((int) $user['id'], TokenService::CLIENT_WEB);

        // 13 days idle: still valid.
        TimeService::freeze('2027-01-14 00:00:00');
        $this->assertNotNull($service->resolve($issued['token']));

        // 15 days idle: dead.
        TimeService::freeze('2027-01-16 00:00:00');
        $this->assertNull($service->resolve($issued['token']));
    }

    public function testTokenDiesAtAbsoluteThirtyDaysEvenWhenUsed(): void
    {
        TimeService::freeze('2027-01-01 00:00:00');

        $user = $this->makeUser('budi');

        $service = new TokenService();
        $issued  = $service->issue((int) $user['id'], TokenService::CLIENT_WEB);

        // Used every day, so the idle clock never expires.
        for ($day = 1; $day <= 30; $day++) {
            TimeService::freeze(sprintf('2027-01-%02d 00:00:00', $day));
            $resolved = $service->resolve($issued['token']);

            if ($resolved !== null) {
                $service->touch((int) $resolved['token']['id']);
            }
        }

        // Day 31: past the absolute 30-day lifetime.
        TimeService::freeze('2027-02-01 00:00:00');

        $this->assertNull($service->resolve($issued['token']));
    }

    public function testRevokedTokenNoLongerResolves(): void
    {
        $user = $this->makeUser('budi');

        $service = new TokenService();
        $issued  = $service->issue((int) $user['id'], TokenService::CLIENT_WEB);

        $resolved = $service->resolve($issued['token']);
        $this->assertNotNull($resolved);

        $service->revoke((int) $resolved['token']['id']);

        $this->assertNull($service->resolve($issued['token']));
    }

    public function testRevokeAllForUserKillsEverySession(): void
    {
        $user = $this->makeUser('budi');

        $service = new TokenService();
        $web     = $service->issue((int) $user['id'], TokenService::CLIENT_WEB);
        $mobile  = $service->issue((int) $user['id'], TokenService::CLIENT_MOBILE);

        $service->revokeAllForUser((int) $user['id']);

        $this->assertNull($service->resolve($web['token']));
        $this->assertNull($service->resolve($mobile['token']));
    }

    public function testDeactivatedAccountCannotUseALiveToken(): void
    {
        $user = $this->makeUser('budi');

        $service = new TokenService();
        $issued  = $service->issue((int) $user['id'], TokenService::CLIENT_WEB);

        db_connect()->table('users')->where('id', (int) $user['id'])
            ->update(['deactivated_at' => TimeService::toStorage(TimeService::now())]);

        $this->assertNull($service->resolve($issued['token']));
    }

    public function testUnknownTokenDoesNotResolve(): void
    {
        $service = new TokenService();

        $this->assertNull($service->resolve('not-a-real-token'));
        $this->assertNull($service->resolve(''));
    }
}
