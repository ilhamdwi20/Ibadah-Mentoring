<?php

namespace App\Filters;

use App\Libraries\ApiResponse;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Role gate for admin routes (PRD Bab 3).
 *
 * Usage in routes: ['filter' => 'role:admin'] or ['filter' => 'role:admin,super_admin'].
 * Admin routes are also usable by super_admin, so 'admin' implies 'super_admin'
 * when the argument list contains 'admin'.
 *
 * A role that is not allowed is answered 403 (the user is authenticated but
 * not permitted). Object-level scoping is enforced separately: anything out
 * of the mentor's groups is 404 (SEC-02).
 */
class RoleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $user = $request->user ?? null;

        if ($user === null) {
            return ApiResponse::error(
                service('response'),
                'UNAUTHENTICATED',
                'Sesi tidak ditemukan. Silakan masuk kembali.',
                401
            );
        }

        $allowed = is_array($arguments) ? $arguments : [];
        $role    = $user['role'] ?? '';

        if ($allowed === []) {
            return null;
        }

        if (in_array('admin', $allowed, true) && $role === 'super_admin') {
            return null;
        }

        if (! in_array($role, $allowed, true)) {
            return ApiResponse::error(
                service('response'),
                'FORBIDDEN',
                'Anda tidak memiliki akses ke sumber daya ini.',
                403
            );
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
