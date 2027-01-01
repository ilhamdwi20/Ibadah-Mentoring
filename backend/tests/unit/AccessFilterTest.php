<?php

namespace Tests\Unit;

use App\Filters\MustChangePasswordFilter;
use App\Filters\RoleFilter;
use Tests\Support\Fase1TestCase;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use Config\App;

/**
 * FR-AUTH-03 and PRD Bab 3: the password-change gate and the role gate.
 *
 * @internal
 */
final class AccessFilterTest extends Fase1TestCase
{
    private function makeRequest(string $path, ?array $user = null): IncomingRequest
    {
        $request = new IncomingRequest(new App(), new URI('http://example.com/' . ltrim($path, '/')), null, new UserAgent());

        if ($user !== null) {
            $request->user = $user;
        }

        return $request;
    }

    public function testEveryPrivateEndpointIsBlockedWhileTheFlagIsSet(): void
    {
        $user = $this->makeUser('budi', 'user', ['must_change_password' => 1]);

        $filter  = new MustChangePasswordFilter();
        $request = $this->makeRequest('api/v1/admin/users', $user);

        $result = $filter->before($request);

        $this->assertNotNull($result);
        $this->assertSame(403, $result->getStatusCode());
        $this->assertStringContainsString('PASSWORD_CHANGE_REQUIRED', $result->getBody());
    }

    public function testMeStaysReachableWhileTheFlagIsSet(): void
    {
        $user = $this->makeUser('budi', 'user', ['must_change_password' => 1]);

        $filter = new MustChangePasswordFilter();

        $this->assertNull($filter->before($this->makeRequest('api/v1/me', $user)));
    }

    public function testChangePasswordAndLogoutStayReachable(): void
    {
        $user = $this->makeUser('budi', 'user', ['must_change_password' => 1]);

        $filter = new MustChangePasswordFilter();

        $this->assertNull($filter->before($this->makeRequest('api/v1/auth/change-password', $user)));
        $this->assertNull($filter->before($this->makeRequest('api/v1/auth/logout', $user)));
    }

    public function testRequestsPassOnceTheFlagIsCleared(): void
    {
        $user = $this->makeUser('budi', 'user', ['must_change_password' => 0]);

        $filter = new MustChangePasswordFilter();

        $this->assertNull($filter->before($this->makeRequest('api/v1/admin/users', $user)));
    }

    public function testRoleGateAllowsTheListedRoles(): void
    {
        $mentor = $this->makeUser('pembina', 'admin');

        $filter  = new RoleFilter();
        $request = $this->makeRequest('api/v1/admin/users', $mentor);

        $this->assertNull($filter->before($request, ['admin']));
    }

    public function testRoleGateAnswers403ForAParticipant(): void
    {
        $user = $this->makeUser('budi', 'user');

        $filter  = new RoleFilter();
        $request = $this->makeRequest('api/v1/admin/users', $user);

        $result = $filter->before($request, ['admin']);

        $this->assertNotNull($result);
        $this->assertSame(403, $result->getStatusCode());
    }

    public function testAdminRoutesAlsoAcceptSuperAdmin(): void
    {
        $super = $this->makeUser('super', 'super_admin');

        $filter  = new RoleFilter();
        $request = $this->makeRequest('api/v1/admin/users', $super);

        // PRD Bab 3: admin endpoints may also be used by super admin.
        $this->assertNull($filter->before($request, ['admin']));
    }

    public function testSuperAdminOnlyRouteRejectsAnAdmin(): void
    {
        $mentor = $this->makeUser('pembina', 'admin');

        $filter  = new RoleFilter();
        $request = $this->makeRequest('api/v1/admin/settings', $mentor);

        $result = $filter->before($request, ['super_admin']);

        $this->assertNotNull($result);
        $this->assertSame(403, $result->getStatusCode());
    }

    public function testRoleGateAnswers401WhenThereIsNoUser(): void
    {
        $filter  = new RoleFilter();
        $request = $this->makeRequest('api/v1/admin/users');

        $result = $filter->before($request, ['admin']);

        $this->assertNotNull($result);
        $this->assertSame(401, $result->getStatusCode());
    }
}
