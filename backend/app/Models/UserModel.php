<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Akun pengguna: users (PRD Bab 8).
 *
 * Roles: user (peserta), admin (pembina), super_admin.
 * No public registration: accounts are created by an admin or the installer.
 * Accounts are never hard-deleted (deactivated_at / anonymized_at instead).
 */
class UserModel extends Model
{
    protected $table            = 'users';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useTimestamps    = true;
    protected $createdField     = 'created_at';
    protected $updatedField     = 'updated_at';
    protected $allowedFields    = [
        'username',
        'name',
        'role',
        'gender',
        'password_hash',
        'must_change_password',
        'temp_password_expires_at',
        'pending_group_id',
        'planned_join_date',
        'deactivated_at',
        'anonymized_at',
    ];

    /**
     * Fields safe to return over the API. Never include password_hash.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'id'                    => (int) $row['id'],
            'username'              => $row['username'],
            'name'                  => $row['name'],
            'role'                  => $row['role'],
            'gender'                => $row['gender'],
            'must_change_password'  => (bool) $row['must_change_password'],
            'pending_group_id'      => $row['pending_group_id'] === null ? null : (int) $row['pending_group_id'],
            'planned_join_date'     => $row['planned_join_date'],
            'deactivated_at'        => $row['deactivated_at'],
            'created_at'            => $row['created_at'],
            'updated_at'            => $row['updated_at'],
        ];
    }

    public function findByUsername(string $username): ?array
    {
        return $this->where('username', $username)->first();
    }

    public function isActive(array $user): bool
    {
        return $user['deactivated_at'] === null;
    }

    public function isSuperAdmin(array $user): bool
    {
        return $user['role'] === 'super_admin';
    }

    public function isAdmin(array $user): bool
    {
        return $user['role'] === 'admin';
    }

    public function isParticipant(array $user): bool
    {
        return $user['role'] === 'user';
    }
}
