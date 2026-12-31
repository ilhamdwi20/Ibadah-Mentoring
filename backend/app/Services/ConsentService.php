<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Consent handling (FR-PRV-01, BR-14, BR-20).
 *
 * Types:
 *  - privacy          : required before an account becomes a participant.
 *  - halangan         : enables the halangan (menstruation) feature for P.
 *  - exact_percentage : lets the mentor see exact percentages (BR-19);
 *                       default is NOT granted.
 *
 * BR-14: the moment a participant grants privacy consent, a membership is
 * created with joined_date = max(planned_join_date, consent date).
 */
final class ConsentService
{
    private BaseConnection $db;
    private AuditLogger $audit;

    public function __construct(?BaseConnection $db = null, ?AuditLogger $audit = null)
    {
        $this->db    = $db ?? db_connect();
        $this->audit = $audit ?? new AuditLogger();
    }

    /**
     * The currently published privacy notice, or null when none exists yet.
     *
     * @return array<string, mixed>|null
     */
    public function currentPrivacyNotice(): ?array
    {
        return $this->db->table('privacy_notices')
            ->where('published_at IS NOT NULL', null, false)
            ->orderBy('published_at', 'DESC')
            ->get()
            ->getRowArray();
    }

    /**
     * The active consent row for a user and type, or null.
     *
     * @return array<string, mixed>|null
     */
    public function active(int $userId, string $type): ?array
    {
        return $this->db->table('consents')
            ->where('user_id', $userId)
            ->where('type', $type)
            ->where('revoked_at IS NULL', null, false)
            ->orderBy('granted_at', 'DESC')
            ->get()
            ->getRowArray();
    }

    public function isGranted(int $userId, string $type): bool
    {
        return $this->active($userId, $type) !== null;
    }

    /**
     * Grant a consent. Idempotent: granting twice keeps the first live row.
     *
     * @return array{ok: bool, error?: string, status?: int, consent?: array<string, mixed>}
     */
    public function grant(int $userId, string $type, ?string $version = null): array
    {
        if (! in_array($type, config('Auth')->consentTypes, true)) {
            return ['ok' => false, 'error' => 'UNKNOWN_CONSENT_TYPE', 'status' => 422];
        }

        if ($this->active($userId, $type) !== null) {
            return ['ok' => true, 'consent' => $this->active($userId, $type)];
        }

        $now = TimeService::toStorage(TimeService::now());

        $row = [
            'user_id'    => $userId,
            'type'       => $type,
            'version'    => $version ?? $this->noticeVersionFor($type),
            'granted_at' => $now,
            'revoked_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->db->table('consents')->insert($row);

        $this->audit->log($userId, AuditLogger::CONSENT_GRANTED, 'consent', $type, ['version' => $row['version']]);

        if ($type === 'privacy') {
            $this->activateMembership($userId);
        }

        return ['ok' => true, 'consent' => $row];
    }

    /**
     * Withdraw a consent and apply the consequences from BR-20.
     *
     * @return array{ok: bool, error?: string, status?: int}
     */
    public function revoke(int $userId, string $type): array
    {
        if (! in_array($type, config('Auth')->consentTypes, true)) {
            return ['ok' => false, 'error' => 'UNKNOWN_CONSENT_TYPE', 'status' => 422];
        }

        $active = $this->active($userId, $type);

        if ($active === null) {
            return ['ok' => false, 'error' => 'CONSENT_NOT_FOUND', 'status' => 404];
        }

        $now = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $this->db->table('consents')
                ->where('id', (int) $active['id'])
                ->update(['revoked_at' => $now, 'updated_at' => $now]);

            // BR-20: withdrawing privacy closes the membership and deactivates
            // the account; reactivation needs a new consent.
            if ($type === 'privacy') {
                $this->closeMembership($userId, $now);
                $this->db->table('users')
                    ->where('id', $userId)
                    ->update(['deactivated_at' => $now, 'updated_at' => $now]);
            }

            // BR-20: withdrawing halangan consent turns the feature off and
            // permanently deletes every halangan period (an exception to BR-06
            // and soft delete). Final snapshots are left untouched; non-Final
            // periods are recalculated automatically on the next read.
            if ($type === 'halangan') {
                $this->db->table('halangan_periods')
                    ->where('user_id', $userId)
                    ->delete();
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        $this->audit->log($userId, AuditLogger::CONSENT_REVOKED, 'consent', $type);

        return ['ok' => true];
    }

    /**
     * BR-14: when privacy consent is granted, the waiting account becomes a
     * participant with a membership starting at max(planned_join_date, today).
     */
    public function activateMembership(int $userId): ?int
    {
        $user = $this->db->table('users')->where('id', $userId)->get()->getRowArray();

        if ($user === null || $user['pending_group_id'] === null) {
            return null;
        }

        // An admin/super_admin account is never a participant (PRD Bab 3).
        if ($user['role'] !== 'user') {
            return null;
        }

        $timezone = $this->groupTimezone((int) $user['pending_group_id']);
        $today    = TimeService::today($timezone);

        $planned = $user['planned_join_date'];
        $joined  = ($planned !== null && $planned > $today) ? $planned : $today;

        // Already an active member: nothing to do (idempotent).
        $existing = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('group_id', (int) $user['pending_group_id'])
            ->where('left_date IS NULL', null, false)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $now = TimeService::toStorage(TimeService::now());

        $this->db->table('group_memberships')->insert([
            'user_id'     => $userId,
            'group_id'    => (int) $user['pending_group_id'],
            'joined_date' => $joined,
            'left_date'   => null,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        $membershipId = (int) $this->db->insertID();

        $this->db->table('users')
            ->where('id', $userId)
            ->update(['pending_group_id' => null, 'updated_at' => $now]);

        $this->audit->log($userId, AuditLogger::MEMBERSHIP_OPENED, 'group_membership', $membershipId, [
            'group_id'    => (int) $user['pending_group_id'],
            'joined_date' => $joined,
        ]);

        return $membershipId;
    }

    /**
     * BR-20: closing the membership on withdrawal. left_date is yesterday in
     * the group's timezone.
     */
    private function closeMembership(int $userId, string $now): void
    {
        $rows = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('left_date IS NULL', null, false)
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            $timezone = $this->groupTimezone((int) $row['group_id']);
            $leftDate = TimeService::addDays(TimeService::today($timezone), -1);

            // A membership that has not started yet is cancelled outright (BR-15).
            if ($leftDate < $row['joined_date']) {
                $this->db->table('group_memberships')->where('id', (int) $row['id'])->delete();

                continue;
            }

            $this->db->table('group_memberships')
                ->where('id', (int) $row['id'])
                ->update(['left_date' => $leftDate, 'updated_at' => $now]);

            $this->audit->log($userId, AuditLogger::MEMBERSHIP_CLOSED, 'group_membership', (int) $row['id'], [
                'group_id'  => (int) $row['group_id'],
                'left_date' => $leftDate,
            ]);
        }
    }

    private function groupTimezone(int $groupId): string
    {
        $group = $this->db->table('groups')->where('id', $groupId)->get()->getRowArray();

        return $group['timezone'] ?? config('Auth')->defaultTimezone;
    }

    /**
     * Version stamped onto a consent: the privacy notice version for
     * 'privacy', otherwise the literal '1'.
     */
    private function noticeVersionFor(string $type): string
    {
        if ($type !== 'privacy') {
            return '1';
        }

        $notice = $this->currentPrivacyNotice();

        return $notice['version'] ?? '1';
    }
}
