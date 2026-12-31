<?php

namespace Tests\Unit;

use App\Libraries\GroupScope;
use Tests\Support\Fase1TestCase;

/**
 * SEC-02 / FR-AUTH-09: object-level authorization and group scoping.
 *
 * A mentor only reaches the groups assigned to them. Anything outside that
 * scope must be answered 404, never 403.
 *
 * @internal
 */
final class GroupScopeTest extends Fase1TestCase
{
    public function testMentorSeesOnlyAssignedGroups(): void
    {
        $own     = $this->makeGroup('Kelompok Binaan');
        $other   = $this->makeGroup('Kelompok Lain');
        $mentor  = $this->makeUser('pembina', 'admin');

        $this->assignMentor($own, (int) $mentor['id']);

        $scope = new GroupScope();

        $this->assertSame([$own], $scope->manageableGroupIds($mentor));
        $this->assertTrue($scope->canManageGroup($mentor, $own));
        $this->assertFalse($scope->canManageGroup($mentor, $other));
    }

    public function testUnassignedMentorHasNoGroups(): void
    {
        $this->makeGroup('Kelompok A');
        $mentor = $this->makeUser('pembina', 'admin');

        $scope = new GroupScope();

        // FR-AUTH-09: an admin without an assignment gets an empty list.
        $this->assertSame([], $scope->manageableGroupIds($mentor));
    }

    public function testSuperAdminReachesEveryGroup(): void
    {
        $a = $this->makeGroup('Kelompok A');
        $b = $this->makeGroup('Kelompok B');

        $super = $this->makeUser('super', 'super_admin');

        $scope = new GroupScope();

        $this->assertSame([$a, $b], $scope->manageableGroupIds($super));
        $this->assertTrue($scope->canManageGroup($super, $a));
        $this->assertTrue($scope->canManageGroup($super, $b));
    }

    public function testParticipantHasNoManageableGroups(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $user    = $this->makeUser('budi', 'user');

        db_connect()->table('group_memberships')->insert([
            'user_id'     => (int) $user['id'],
            'group_id'    => $groupId,
            'joined_date' => '2027-01-01',
            'left_date'   => null,
            'created_at'  => '2027-01-01 00:00:00',
            'updated_at'  => '2027-01-01 00:00:00',
        ]);

        $scope = new GroupScope();

        // A participant is never a manager of their own group.
        $this->assertSame([], $scope->manageableGroupIds($user));
        $this->assertFalse($scope->canManageGroup($user, $groupId));
    }

    public function testMentorWithSeveralGroupsReachesAllOfThem(): void
    {
        $a      = $this->makeGroup('Kelompok A');
        $b      = $this->makeGroup('Kelompok B');
        $mentor = $this->makeUser('pembina', 'admin');

        $this->assignMentor($a, (int) $mentor['id']);
        $this->assignMentor($b, (int) $mentor['id']);

        $this->assertSame([$a, $b], (new GroupScope())->manageableGroupIds($mentor));
    }
}
