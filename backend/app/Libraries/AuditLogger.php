<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * SEC-11: append-only audit log.
 *
 * Only insert() is exposed. There is deliberately no update or delete method,
 * and no API route that could reach one. SEC-12 also applies: never write a
 * password, a token, a sickness reason or halangan data into metadata.
 */
final class AuditLogger
{
    /**
     * Actions recorded in Fase 1.
     */
    public const LOGIN_FAILED        = 'login_failed';
    public const LOGIN_SUCCESS       = 'login_success';
    public const LOGOUT              = 'logout';
    public const PASSWORD_CHANGED    = 'password_changed';
    public const PASSWORD_RESET      = 'password_reset';
    public const ROLE_CHANGED        = 'role_changed';
    public const USER_CREATED        = 'user_created';
    public const USER_UPDATED        = 'user_updated';
    public const USER_DEACTIVATED    = 'user_deactivated';
    public const USER_REACTIVATED    = 'user_reactivated';
    public const CONSENT_GRANTED     = 'consent_granted';
    public const CONSENT_REVOKED     = 'consent_revoked';
    public const MEMBERSHIP_OPENED   = 'membership_opened';
    public const MEMBERSHIP_CLOSED   = 'membership_closed';
    public const PRIVACY_NOTICE_PUBLISHED = 'privacy_notice_published';
    public const SETTING_CHANGED     = 'setting_changed';
    public const EXPORT_GENERATED    = 'export_generated';

    /**
     * Actions recorded in Fase 2 (mentoring).
     */
    public const SESSION_CREATED    = 'session_created';
    public const SESSION_UPDATED    = 'session_updated';
    public const SESSION_CANCELLED  = 'session_cancelled';
    public const SESSION_FINALIZED  = 'session_finalized';
    public const ATTENDANCE_SCANNED = 'attendance_scanned';
    public const ATTENDANCE_SET     = 'attendance_set';
    public const ATTENDANCE_CORRECTED = 'attendance_corrected';
    public const HEADCOUNT_SET      = 'headcount_set';
    public const MENTORING_WEEKDAY_CHANGED = 'mentoring_weekday_changed';

    /**
     * Actions recorded in Fase 3 (yaumiyah).
     */
    public const HALANGAN_PERIOD_CREATED = 'halangan_period_created';
    public const HALANGAN_PERIOD_UPDATED = 'halangan_period_updated';
    public const HALANGAN_PERIOD_DELETED = 'halangan_period_deleted';
    public const REPORT_SNAPSHOT_CREATED = 'report_snapshot_created';

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Record one immutable event.
     *
     * @param array<string, mixed> $metadata
     */
    public function log(
        ?int $actorId,
        string $action,
        ?string $objectType = null,
        string|int|null $objectId = null,
        array $metadata = []
    ): void {
        $now = TimeService::toStorage(TimeService::now());

        $this->db->table('audit_logs')->insert([
            'actor_id'    => $actorId,
            'action'      => $action,
            'object_type' => $objectType,
            'object_id'   => $objectId === null ? null : (string) $objectId,
            'metadata'    => $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE),
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }
}
