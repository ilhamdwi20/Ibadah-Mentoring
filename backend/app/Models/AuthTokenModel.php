<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * auth_tokens (PRD Bab 8, FR-AUTH-02).
 */
class AuthTokenModel extends Model
{
    protected $table         = 'auth_tokens';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $allowedFields = [
        'user_id',
        'token_hash',
        'client',
        'last_used_at',
        'expires_at',
        'revoked_at',
    ];
}
