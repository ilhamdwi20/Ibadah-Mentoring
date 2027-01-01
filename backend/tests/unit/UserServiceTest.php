<?php

namespace Tests\Unit;

use App\Libraries\PasswordService;
use App\Libraries\TimeService;
use App\Services\UserService;
use Tests\Support\Fase1TestCase;

/**
 * FR-AUTH-01, 05, 08, 09; BR-14, BR-15: account creation and deactivation.
 *
 * @internal
 */
final class UserServiceTest extends Fase1TestCase
{
    public function testMentorCreatesAWaitingParticipantInTheirOwnGroup(): void
    {
        TimeService::freeze('2027-01-01 03:00:00');

        $groupId = $this->makeGroup('Kelompok A');
        $mentor  = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);

        $result = (new UserService())->createParticipant($mentor, [
            'username'          => 'budi',
            'name'              => 'Budi Santoso',
            'gender'            => 'L',
            'group_id'          => $groupId,
            'planned_join_date' => '2027-01-05',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertGreaterThanOrEqual(12, strlen($result['temporary_password']));

        $user = $result['user'];

        $this->assertSame('user', $user['role']);
        $this->assertSame(1, (int) $user['must_change_password']);
        $this->assertSame($groupId, (int) $user['pending_group_id']);
        $this->assertSame('2027-01-05', $user['planned_join_date']);
        $this->assertNull($user['deactivated_at']);
        // FR-AUTH-07: a new-account temporary password is valid for 7 days.
        $this->assertSame('2027-01-08 03:00:00', $user['temp_password_expires_at']);
    }

    public function testTemporaryPasswordIsStoredHashedAndWorksForLogin(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $mentor  = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);

        $result = (new UserService())->createParticipant($mentor, [
            'username' => 'budi',
            'name'     => 'Budi Santoso',
            'gender'   => 'L',
            'group_id' => $groupId,
        ]);

        $stored = db_connect()->table('users')->where('id', (int) $result['user']['id'])->get()->getRowArray();

        $this->assertNotSame($result['temporary_password'], $stored['password_hash']);
        $this->assertTrue(PasswordService::verify($result['temporary_password'], $stored['password_hash']));
    }

    public function testCreatingInAGroupOutsideScopeIsNotFoundNotForbidden(): void
    {
        $ownGroup   = $this->makeGroup('Kelompok Binaan');
        $otherGroup = $this->makeGroup('Kelompok Lain');

        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($ownGroup, (int) $mentor['id']);

        $result = (new UserService())->createParticipant($mentor, [
            'username' => 'budi',
            'name'     => 'Budi Santoso',
            'gender'   => 'L',
            'group_id' => $otherGroup,
        ]);

        // SEC-02: out of scope is 404 so the group's existence is not leaked.
        $this->assertFalse($result['ok']);
        $this->assertSame('NOT_FOUND', $result['error']);
        $this->assertSame(404, $result['status']);
    }

    public function testDuplicateUsernameIsRejected(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $mentor  = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);

        $this->makeUser('budi');

        $result = (new UserService())->createParticipant($mentor, [
            'username' => 'budi',
            'name'     => 'Budi Santoso',
            'gender'   => 'L',
            'group_id' => $groupId,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertArrayHasKey('username', $result['fields']);
    }

    public function testValidationRejectsMissingFields(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $mentor  = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);

        $result = (new UserService())->createParticipant($mentor, [
            'username' => '',
            'name'     => '',
            'gender'   => 'X',
            'group_id' => 0,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertArrayHasKey('username', $result['fields']);
        $this->assertArrayHasKey('name', $result['fields']);
        $this->assertArrayHasKey('gender', $result['fields']);
        $this->assertArrayHasKey('group_id', $result['fields']);
    }

    public function testNoAgeOrBirthDateIsCollected(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $mentor  = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);

        // PO-01: a birth date in the payload is ignored, not stored.
        $result = (new UserService())->createParticipant($mentor, [
            'username'    => 'budi',
            'name'        => 'Budi Santoso',
            'gender'      => 'L',
            'group_id'    => $groupId,
            'birth_date'  => '2000-01-01',
            'age'         => 26,
        ]);

        $this->assertTrue($result['ok']);

        $stored = db_connect()->table('users')->where('id', (int) $result['user']['id'])->get()->getRowArray();
        $this->assertArrayNotHasKey('birth_date', $stored);
        $this->assertArrayNotHasKey('age', $stored);
    }

    public function testListUsersIsLimitedToTheMentorsGroups(): void
    {
        $own   = $this->makeGroup('Kelompok Binaan');
        $other = $this->makeGroup('Kelompok Lain');

        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($own, (int) $mentor['id']);

        $this->makeUser('budi', 'user', ['pending_group_id' => $own]);
        $this->makeUser('andi', 'user', ['pending_group_id' => $other]);

        $users    = (new UserService())->listUsers($mentor);
        $usernames = array_column($users, 'username');

        $this->assertContains('budi', $usernames);
        $this->assertNotContains('andi', $usernames);
    }

    public function testFindInScopeHidesAccountsFromOtherGroups(): void
    {
        $own   = $this->makeGroup('Kelompok Binaan');
        $other = $this->makeGroup('Kelompok Lain');

        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($own, (int) $mentor['id']);

        $mine   = $this->makeUser('budi', 'user', ['pending_group_id' => $own]);
        $theirs = $this->makeUser('andi', 'user', ['pending_group_id' => $other]);

        $service = new UserService();

        $this->assertNotNull($service->findInScope($mentor, (int) $mine['id']));
        $this->assertNull($service->findInScope($mentor, (int) $theirs['id']));
    }

    public function testDeactivatingClosesMembershipOnThePreviousDay(): void
    {
        TimeService::freeze('2027-01-20 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta');
        $super   = $this->makeUser('super', 'super_admin');
        $user    = $this->makeUser('budi', 'user');

        db_connect()->table('group_memberships')->insert([
            'user_id'     => (int) $user['id'],
            'group_id'    => $groupId,
            'joined_date' => '2027-01-05',
            'left_date'   => null,
            'created_at'  => '2027-01-05 00:00:00',
            'updated_at'  => '2027-01-05 00:00:00',
        ]);

        $result = (new UserService())->deactivate($super, (int) $user['id']);

        $this->assertTrue($result['ok']);

        $membership = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->get()
            ->getRowArray();

        // BR-15: deactivating on day D closes the membership on D-1.
        $this->assertSame('2027-01-19', $membership['left_date']);

        $refreshed = db_connect()->table('users')->where('id', (int) $user['id'])->get()->getRowArray();
        $this->assertNotNull($refreshed['deactivated_at']);
    }

    public function testDeactivationRevokesLiveTokens(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $user    = $this->makeUser('budi', 'user', ['pending_group_id' => $groupId]);

        $tokens = new \App\Libraries\TokenService();
        $issued = $tokens->issue((int) $user['id'], \App\Libraries\TokenService::CLIENT_WEB);

        (new UserService())->deactivate($super, (int) $user['id']);

        $this->assertNull($tokens->resolve($issued['token']));
    }

    public function testOnlySuperAdminCanChangeRole(): void
    {
        $mentor = $this->makeUser('pembina', 'admin');
        $target = $this->makeUser('budi', 'user');

        $result = (new UserService())->changeRole($mentor, (int) $target['id'], 'admin');

        $this->assertFalse($result['ok']);
        $this->assertSame('FORBIDDEN', $result['error']);
        $this->assertSame(403, $result['status']);
    }

    public function testSuperAdminCanChangeRole(): void
    {
        $super  = $this->makeUser('super', 'super_admin');
        $target = $this->makeUser('budi', 'user');

        $result = (new UserService())->changeRole($super, (int) $target['id'], 'admin');

        $this->assertTrue($result['ok']);

        $refreshed = db_connect()->table('users')->where('id', (int) $target['id'])->get()->getRowArray();
        $this->assertSame('admin', $refreshed['role']);
    }

    public function testUnknownRoleIsRejected(): void
    {
        $super  = $this->makeUser('super', 'super_admin');
        $target = $this->makeUser('budi', 'user');

        $result = (new UserService())->changeRole($super, (int) $target['id'], 'root');

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
    }

    public function testMentorCannotDeactivateAnAccountOutsideTheirScope(): void
    {
        $own   = $this->makeGroup('Kelompok Binaan');
        $other = $this->makeGroup('Kelompok Lain');

        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($own, (int) $mentor['id']);

        $target = $this->makeUser('andi', 'user', ['pending_group_id' => $other]);

        $result = (new UserService())->deactivate($mentor, (int) $target['id']);

        $this->assertFalse($result['ok']);
        $this->assertSame('NOT_FOUND', $result['error']);
        $this->assertSame(404, $result['status']);
    }
}
