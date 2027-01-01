<?php

namespace Tests\Unit;

use App\Libraries\AuditLogger;
use Tests\Support\Fase1TestCase;

/**
 * SEC-11: the audit log is append-only.
 *
 * @internal
 */
final class AuditLoggerTest extends Fase1TestCase
{
    public function testAnEventIsStored(): void
    {
        $actor = $this->makeUser('pembina', 'admin');

        (new AuditLogger())->log((int) $actor['id'], AuditLogger::LOGIN_SUCCESS, 'auth', 'pembina', [
            'client' => 'web',
        ]);

        $row = db_connect()->table('audit_logs')->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertSame((int) $actor['id'], (int) $row['actor_id']);
        $this->assertSame(AuditLogger::LOGIN_SUCCESS, $row['action']);
        $this->assertSame('auth', $row['object_type']);
        $this->assertSame('pembina', $row['object_id']);
        $this->assertSame('{"client":"web"}', $row['metadata']);
    }

    public function testAnEventWithoutAnActorIsStillRecorded(): void
    {
        // A failed login for an unknown username has no actor id.
        (new AuditLogger())->log(null, AuditLogger::LOGIN_FAILED, 'auth', 'ghost');

        $row = db_connect()->table('audit_logs')->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertNull($row['actor_id']);
        $this->assertSame(AuditLogger::LOGIN_FAILED, $row['action']);
    }

    public function testEventsAccumulateWithoutOverwriting(): void
    {
        $actor = $this->makeUser('pembina', 'admin');
        $audit = new AuditLogger();

        $audit->log((int) $actor['id'], AuditLogger::LOGIN_SUCCESS, 'auth', 'pembina');
        $audit->log((int) $actor['id'], AuditLogger::PASSWORD_CHANGED, 'user', (int) $actor['id']);
        $audit->log((int) $actor['id'], AuditLogger::LOGOUT, 'auth', 'pembina');

        $count = db_connect()->table('audit_logs')->countAllResults();

        $this->assertSame(3, $count);
    }

    public function testEmptyMetadataIsStoredAsNull(): void
    {
        (new AuditLogger())->log(null, AuditLogger::LOGIN_SUCCESS, 'auth', 'x');

        $row = db_connect()->table('audit_logs')->get()->getRowArray();

        $this->assertNull($row['metadata']);
    }

    public function testEveryFase1ActionConstantIsADistinctString(): void
    {
        $actions = [
            AuditLogger::LOGIN_FAILED,
            AuditLogger::LOGIN_SUCCESS,
            AuditLogger::LOGOUT,
            AuditLogger::PASSWORD_CHANGED,
            AuditLogger::PASSWORD_RESET,
            AuditLogger::ROLE_CHANGED,
            AuditLogger::USER_CREATED,
            AuditLogger::USER_DEACTIVATED,
            AuditLogger::USER_REACTIVATED,
            AuditLogger::CONSENT_GRANTED,
            AuditLogger::CONSENT_REVOKED,
            AuditLogger::MEMBERSHIP_OPENED,
            AuditLogger::MEMBERSHIP_CLOSED,
            AuditLogger::SETTING_CHANGED,
            AuditLogger::EXPORT_GENERATED,
        ];

        $this->assertCount(count($actions), array_unique($actions));
    }

    public function testTheLoggerExposesNoUpdateOrDeleteMethod(): void
    {
        $reflection = new \ReflectionClass(AuditLogger::class);

        $this->assertFalse($reflection->hasMethod('update'));
        $this->assertFalse($reflection->hasMethod('delete'));
        $this->assertFalse($reflection->hasMethod('remove'));
        $this->assertTrue($reflection->hasMethod('log'));
    }
}
