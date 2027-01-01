<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\MembershipRules;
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
 *
 * BR-20: consent is versioned against the privacy notice. When a material
 * notice is published after the user's consent, the old consent no longer
 * counts; the user must re-consent and a new consent row is recorded.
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
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
    }

    /**
     * The latest published notice flagged as material, or null.
     *
     * @return array<string, mixed>|null
     */
    public function latestMaterialNotice(): ?array
    {
        return $this->db->table('privacy_notices')
            ->where('published_at IS NOT NULL', null, false)
            ->where('is_material', 1)
            ->orderBy('published_at', 'DESC')
            ->orderBy('id', 'DESC')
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
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
    }

    /**
     * Whether a consent is currently valid. For privacy this also requires
     * that the accepted notice is at least as new as the latest material
     * notice (BR-20).
     */
    public function isGranted(int $userId, string $type): bool
    {
        $active = $this->active($userId, $type);

        if ($active === null) {
            return false;
        }

        if ($type !== 'privacy') {
            return true;
        }

        return $this->privacyConsentIsCurrent($active);
    }

    /**
     * BR-20: a privacy consent accepted before the latest material notice is
     * stale and must be granted again.
     *
     * @param array<string, mixed> $consent
     */
    public function privacyConsentIsCurrent(array $consent): bool
    {
        $material = $this->latestMaterialNotice();

        if ($material === null) {
            return true;
        }

        $accepted = $this->db->table('privacy_notices')
            ->where('version', (string) $consent['version'])
            ->get()
            ->getRowArray();

        if ($accepted === null) {
            return false;
        }

        // id mengikuti urutan penerbitan; versi yang diterima harus sama atau
        // lebih baru daripada pemberitahuan material terakhir.
        return (int) $accepted['id'] >= (int) $material['id'];
    }

    /**
     * Grant a consent. Idempotent for the same version: granting twice keeps
     * the first live row. For privacy, a newer published version supersedes
     * the old row so BR-20 re-consent is recorded as a new consent.
     *
     * @return array{ok: bool, error?: string, status?: int, consent?: array<string, mixed>}
     */
    public function grant(int $userId, string $type, ?string $version = null): array
    {
        if (! in_array($type, config('Auth')->consentTypes, true)) {
            return ['ok' => false, 'error' => 'UNKNOWN_CONSENT_TYPE', 'status' => 422];
        }

        $user = $this->db->table('users')->where('id', $userId)->get()->getRowArray();

        if ($user === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        // BR-19 / FR-YMY-05: halangan and exact_percentage only apply to P.
        if (in_array($type, ['halangan', 'exact_percentage'], true) && $user['gender'] !== 'P') {
            return ['ok' => false, 'error' => 'NOT_APPLICABLE', 'status' => 422];
        }

        $targetVersion = $version ?? $this->noticeVersionFor($type);
        $active        = $this->active($userId, $type);

        if ($active !== null) {
            $sameVersion = (string) ($active['version'] ?? '') === (string) $targetVersion;

            if ($type !== 'privacy' || $sameVersion) {
                // Same version: idempotent. Still ensure a waiting/restored
                // participant is attached to a group when privacy is granted.
                if ($type === 'privacy') {
                    $this->activateMembership($userId);
                }

                return ['ok' => true, 'consent' => $this->active($userId, $type) ?? $active];
            }
        }

        $now = TimeService::toStorage(TimeService::now());

        $row = [
            'user_id'    => $userId,
            'type'       => $type,
            'version'    => $targetVersion,
            'granted_at' => $now,
            'revoked_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->db->transBegin();

        try {
            if ($active !== null && $type === 'privacy') {
                // Superseded by a newer notice version. This is not a
                // withdrawal: membership and account stay active.
                $this->db->table('consents')
                    ->where('id', (int) $active['id'])
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);
            }

            $this->db->table('consents')->insert($row);
            $row['id'] = (int) $this->db->insertID();

            $metadata = ['version' => $row['version']];

            if ($active !== null && $type === 'privacy') {
                $metadata['superseded_version'] = (string) $active['version'];
            }

            $this->audit->log($userId, AuditLogger::CONSENT_GRANTED, 'consent', $type, $metadata);

            if ($type === 'privacy') {
                $this->activateMembership($userId);
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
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
            // Semua baris hidup untuk jenis ini dicabut; data lama bisa saja
            // memiliki lebih dari satu baris hidup.
            $this->db->table('consents')
                ->where('user_id', $userId)
                ->where('type', $type)
                ->where('revoked_at IS NULL', null, false)
                ->update(['revoked_at' => $now, 'updated_at' => $now]);

            // BR-20: withdrawing privacy closes the membership, deactivates
            // the account, and revokes every live token; reactivation needs a
            // new consent.
            if ($type === 'privacy') {
                $this->closeMembership($userId, $now);
                $this->db->table('users')
                    ->where('id', $userId)
                    ->update(['deactivated_at' => $now, 'updated_at' => $now]);

                $this->db->table('auth_tokens')
                    ->where('user_id', $userId)
                    ->where('revoked_at IS NULL', null, false)
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);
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
     * Publish a new privacy notice version (FR-PRV-01, BR-20).
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, notice?: array<string, mixed>}
     */
    public function publishPrivacyNotice(array $actor, array $input): array
    {
        if (($actor['role'] ?? '') !== 'super_admin') {
            return ['ok' => false, 'error' => 'FORBIDDEN', 'status' => 403];
        }

        $errors = [];
        $allowed = ['version', 'body', 'is_material'];

        foreach (array_keys($input) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        $version = trim((string) (is_scalar($input['version'] ?? null) ? $input['version'] : ''));

        if ($version === '' || strlen($version) > 32) {
            $errors['version'] = ['Versi wajib diisi, maksimal 32 karakter.'];
        } elseif (preg_match('/^[A-Za-z0-9._-]+$/', $version) !== 1) {
            $errors['version'] = ['Versi hanya boleh berisi huruf, angka, titik, garis bawah, atau tanda hubung.'];
        }

        $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';

        if ($body === '') {
            $errors['body'] = ['Isi pemberitahuan wajib diisi.'];
        } elseif (mb_strlen($body) > 50000) {
            $errors['body'] = ['Isi pemberitahuan maksimal 50.000 karakter.'];
        }

        $isMaterialRaw = $input['is_material'] ?? false;
        $isMaterial    = null;

        if (is_bool($isMaterialRaw)) {
            $isMaterial = $isMaterialRaw;
        } elseif ($isMaterialRaw === 0 || $isMaterialRaw === 1 || $isMaterialRaw === '0' || $isMaterialRaw === '1') {
            $isMaterial = (int) $isMaterialRaw === 1;
        } else {
            $errors['is_material'] = ['is_material harus boolean.'];
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'VALIDATION_ERROR', 'status' => 422, 'fields' => $errors];
        }

        if ($this->db->table('privacy_notices')->where('version', $version)->countAllResults() > 0) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['version' => ['Versi sudah diterbitkan.']],
            ];
        }

        $now = TimeService::toStorage(TimeService::now());

        $row = [
            'version'      => $version,
            'body'         => $body,
            'is_material'  => $isMaterial ? 1 : 0,
            'published_at' => $now,
            'created_at'   => $now,
            'updated_at'   => $now,
        ];

        try {
            $this->db->table('privacy_notices')->insert($row);
        } catch (\Throwable $e) {
            // Balapan versi yang sama: jawab sebagai validasi, bukan 500.
            if ($this->db->table('privacy_notices')->where('version', $version)->countAllResults() > 0) {
                return [
                    'ok'     => false,
                    'error'  => 'VALIDATION_ERROR',
                    'status' => 422,
                    'fields' => ['version' => ['Versi sudah diterbitkan.']],
                ];
            }

            throw $e;
        }

        $row['id'] = (int) $this->db->insertID();

        $this->audit->log((int) $actor['id'], AuditLogger::PRIVACY_NOTICE_PUBLISHED, 'privacy_notice', (string) $row['id'], [
            'version'     => $version,
            'is_material' => $isMaterial,
        ]);

        return ['ok' => true, 'notice' => $row];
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
     * BR-20 / BR-15: closing the membership on withdrawal. left_date is
     * yesterday in the group's timezone, unless a closed session in that
     * group happened later (then that session date is kept inside history).
     */
    private function closeMembership(int $userId, string $now): void
    {
        $rows = $this->db->table('group_memberships')
            ->where('user_id', $userId)
            ->where('left_date IS NULL', null, false)
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            $groupId  = (int) $row['group_id'];
            $timezone = $this->groupTimezone($groupId);
            $today    = TimeService::today($timezone);
            $leftDate = MembershipRules::closingLeftDate($this->db, $groupId, $today, $timezone);

            // A membership that has not started yet is cancelled outright (BR-15).
            if ($leftDate < $row['joined_date']) {
                $this->db->table('group_memberships')->where('id', (int) $row['id'])->delete();

                // BR-20: akun yang keanggotaannya batal tetap menunggu di
                // kelompok semula agar dapat menyetujui ulang dan bergabung
                // kembali.
                $this->db->table('users')->where('id', $userId)
                    ->where('pending_group_id', null)
                    ->update(['pending_group_id' => $groupId, 'updated_at' => $now]);

                $this->audit->log($userId, AuditLogger::MEMBERSHIP_CLOSED, 'group_membership', (int) $row['id'], [
                    'group_id' => $groupId,
                    'cancelled' => true,
                ]);

                continue;
            }

            $this->db->table('group_memberships')
                ->where('id', (int) $row['id'])
                ->update(['left_date' => $leftDate, 'updated_at' => $now]);

            $this->audit->log($userId, AuditLogger::MEMBERSHIP_CLOSED, 'group_membership', (int) $row['id'], [
                'group_id'  => $groupId,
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
