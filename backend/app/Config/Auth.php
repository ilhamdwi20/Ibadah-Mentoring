<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Authentication and session policy for Ibadah Mentoring.
 *
 * Every number here mirrors a requirement in docs/PRD.md:
 *  - FR-AUTH-02: idle 14 days, absolute 30 days, 5 failures / 15 minutes / account.
 *  - FR-AUTH-07: temp password 12+ chars, valid 24 h (reset) or 7 days (new account).
 *  - SEC-04: HttpOnly, Secure, SameSite=Lax cookie for the web client.
 */
class Auth extends BaseConfig
{
    /**
     * Cookie that carries the opaque session token for the web client.
     */
    public string $cookieName = 'ihm_session';

    /**
     * Header used by mobile clients to send the bearer token.
     */
    public string $bearerHeader = 'Authorization';

    /**
     * Idle timeout in seconds (14 days). A token not used for this long dies.
     */
    public int $idleTtl = 14 * 24 * 3600;

    /**
     * Absolute token lifetime in seconds (30 days). Never extended.
     */
    public int $absoluteTtl = 30 * 24 * 3600;

    /**
     * Lifetime of a temporary password for a newly created account (7 days).
     */
    public int $tempPasswordTtlNewAccount = 7 * 24 * 3600;

    /**
     * Lifetime of a temporary password produced by a reset (24 hours).
     */
    public int $tempPasswordTtlReset = 24 * 3600;

    /**
     * Minimum length of a user-chosen password (FR-AUTH-07).
     */
    public int $minPasswordLength = 8;

    /**
     * Minimum length of a generated temporary password (FR-AUTH-07).
     */
    public int $tempPasswordLength = 12;

    /**
     * Login throttling: attempts allowed inside the window, per account.
     */
    public int $loginMaxAttempts = 5;

    /**
     * Login throttling window in seconds (15 minutes).
     */
    public int $loginWindow = 15 * 60;

    /**
     * Login throttling: attempts allowed inside the window, per IP (PO-15).
     */
    public int $loginMaxAttemptsPerIp = 100;

    /**
     * Scan throttling: requests per minute per account (SEC-09).
     */
    public int $scanMaxAttemptsPerMinute = 10;

    /**
     * Roles recognised by the platform. Order matters for hierarchy checks.
     *
     * @var list<string>
     */
    public array $roles = ['user', 'admin', 'super_admin'];

    /**
     * Consent types accepted by the consents table.
     *
     * @var list<string>
     */
    public array $consentTypes = ['privacy', 'halangan', 'exact_percentage'];

    /**
     * Timezone used to resolve "today" when no group is in scope.
     */
    public string $defaultTimezone = 'Asia/Jakarta';

    /**
     * Allowed group timezones (BR-01).
     *
     * @var list<string>
     */
    public array $groupTimezones = ['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura'];
}
