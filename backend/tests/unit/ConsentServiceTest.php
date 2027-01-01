<?php

namespace Tests\Unit;

use App\Libraries\TimeService;
use App\Services\ConsentService;
use Tests\Support\Fase1TestCase;

/**
 * FR-PRV-01, BR-14, BR-20: consent grant/revoke and account activation.
 *
 * @internal
 */
final class ConsentServiceTest extends Fase1TestCase
{
    public function testPrivacyConsentTurnsAWaitingAccountIntoAParticipant(): void
    {
        TimeService::freeze('2027-01-05 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta');
        $this->publishPrivacyNotice('1.0');

        $user = $this->makeUser('budi', 'user', [
            'must_change_password' => 1,
            'pending_group_id'     => $groupId,
            'planned_join_date'    => null,
        ]);

        $result = (new ConsentService())->grant((int) $user['id'], 'privacy');

        $this->assertTrue($result['ok']);
        $this->assertSame('1.0', $result['consent']['version']);

        $membership = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->get()
            ->getRowArray();

        $this->assertNotNull($membership);
        $this->assertSame($groupId, (int) $membership['group_id']);
        // BR-14: joined_date = the consent date when no later plan exists.
        $this->assertSame('2027-01-05', $membership['joined_date']);
        $this->assertNull($membership['left_date']);

        $refreshed = db_connect()->table('users')->where('id', (int) $user['id'])->get()->getRowArray();
        $this->assertNull($refreshed['pending_group_id']);
    }

    public function testPlannedJoinDateWinsWhenItIsLaterThanConsent(): void
    {
        TimeService::freeze('2027-01-05 03:00:00');

        $groupId = $this->makeGroup('Kelompok A');
        $this->publishPrivacyNotice('1.0');

        $user = $this->makeUser('budi', 'user', [
            'pending_group_id'  => $groupId,
            'planned_join_date' => '2027-01-10',
        ]);

        (new ConsentService())->grant((int) $user['id'], 'privacy');

        $membership = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->get()
            ->getRowArray();

        // BR-14: max(planned_join_date, consent date) = the plan.
        $this->assertSame('2027-01-10', $membership['joined_date']);
    }

    public function testJoiningDateFollowsTheGroupTimezone(): void
    {
        // 2027-01-05 16:30 UTC is 2027-01-06 01:30 in Jayapura (UTC+9).
        TimeService::freeze('2027-01-05 16:30:00');

        $groupId = $this->makeGroup('Kelompok Timur', 'Asia/Jayapura');
        $this->publishPrivacyNotice('1.0');

        $user = $this->makeUser('budi', 'user', ['pending_group_id' => $groupId]);

        (new ConsentService())->grant((int) $user['id'], 'privacy');

        $membership = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->get()
            ->getRowArray();

        // BR-01: "today" is the timezone of the group.
        $this->assertSame('2027-01-06', $membership['joined_date']);
    }

    public function testGrantingTwiceIsIdempotent(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $this->publishPrivacyNotice('1.0');
        $user = $this->makeUser('budi', 'user', ['pending_group_id' => $groupId]);

        $service = new ConsentService();
        $service->grant((int) $user['id'], 'privacy');
        $service->grant((int) $user['id'], 'privacy');

        $count = db_connect()->table('consents')
            ->where('user_id', (int) $user['id'])
            ->where('type', 'privacy')
            ->countAllResults();

        $this->assertSame(1, $count);
    }

    public function testAdminAccountIsNeverTurnedIntoAParticipant(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $user    = $this->makeUser('pembina', 'admin', ['pending_group_id' => $groupId]);

        (new ConsentService())->grant((int) $user['id'], 'privacy');

        $count = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->countAllResults();

        // PRD Bab 3: admin accounts never enter the participant list.
        $this->assertSame(0, $count);
    }

    public function testRevokingPrivacyClosesMembershipAndDeactivatesTheAccount(): void
    {
        TimeService::freeze('2027-01-10 03:00:00');

        $groupId = $this->makeGroup('Kelompok A');
        $this->publishPrivacyNotice('1.0');

        $user = $this->makeUser('budi', 'user', ['pending_group_id' => $groupId]);

        $service = new ConsentService();
        $service->grant((int) $user['id'], 'privacy');

        // The membership starts on the grant date (2027-01-10); revoking on the
        // same day would make left_date 2027-01-09, i.e. before joined_date, so
        // BR-15 cancels the row outright. Move a day forward first.
        TimeService::freeze('2027-01-11 03:00:00');
        $result = $service->revoke((int) $user['id'], 'privacy');

        $this->assertTrue($result['ok']);

        $membership = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->get()
            ->getRowArray();

        // BR-20: membership closes on the day before withdrawal.
        $this->assertNotNull($membership);
        $this->assertSame('2027-01-10', $membership['left_date']);

        $refreshed = db_connect()->table('users')->where('id', (int) $user['id'])->get()->getRowArray();
        $this->assertNotNull($refreshed['deactivated_at']);
    }

    public function testRevokingAnUnknownConsentIsNotFound(): void
    {
        $user = $this->makeUser('budi');

        $result = (new ConsentService())->revoke((int) $user['id'], 'privacy');

        $this->assertFalse($result['ok']);
        $this->assertSame('CONSENT_NOT_FOUND', $result['error']);
        $this->assertSame(404, $result['status']);
    }

    public function testUnknownConsentTypeIsRejected(): void
    {
        $user = $this->makeUser('budi');

        $result = (new ConsentService())->grant((int) $user['id'], 'marketing');

        $this->assertFalse($result['ok']);
        $this->assertSame('UNKNOWN_CONSENT_TYPE', $result['error']);
        $this->assertSame(422, $result['status']);
    }

    public function testHalanganConsentDoesNotCreateAMembership(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $user    = $this->makeUser('siti', 'user', [
            'gender'           => 'P',
            'pending_group_id' => $groupId,
        ]);

        (new ConsentService())->grant((int) $user['id'], 'halangan');

        $memberships = db_connect()->table('group_memberships')->where('user_id', (int) $user['id'])->countAllResults();
        $consents    = db_connect()->table('consents')->where('user_id', (int) $user['id'])->countAllResults();

        // Only privacy consent activates participation (BR-14).
        $this->assertSame(0, $memberships);
        $this->assertSame(1, $consents);
    }

    public function testFairnessConsentDefaultsToNotGranted(): void
    {
        $user = $this->makeUser('siti', 'user', ['gender' => 'P']);

        // BR-19: exact_percentage is opt-in and unchecked by default.
        $this->assertFalse((new ConsentService())->isGranted((int) $user['id'], 'exact_percentage'));
    }

    public function testGrantingAndRevokingExactPercentage(): void
    {
        $user    = $this->makeUser('siti', 'user', ['gender' => 'P']);
        $service = new ConsentService();

        $service->grant((int) $user['id'], 'exact_percentage');
        $this->assertTrue($service->isGranted((int) $user['id'], 'exact_percentage'));

        $service->revoke((int) $user['id'], 'exact_percentage');
        $this->assertFalse($service->isGranted((int) $user['id'], 'exact_percentage'));
    }

    public function testCurrentPrivacyNoticeIsTheLatestPublishedOne(): void
    {
        TimeService::freeze('2027-01-01 00:00:00');
        $this->publishPrivacyNotice('1.0');

        TimeService::freeze('2027-02-01 00:00:00');
        $this->publishPrivacyNotice('2.0');

        $notice = (new ConsentService())->currentPrivacyNotice();

        $this->assertSame('2.0', $notice['version']);
    }
}
