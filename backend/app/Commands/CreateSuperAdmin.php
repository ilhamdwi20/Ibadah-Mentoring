<?php

namespace App\Commands;

use App\Libraries\AuditLogger;
use App\Libraries\PasswordService;
use App\Libraries\TimeService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Creates the first super admin (PRD Bab 3).
 *
 * This is deliberately a server command, not an API endpoint: there is no
 * public registration and the first account cannot be created over HTTP.
 *
 *   php spark ihm:create-superadmin --username=admin --name="Nama Admin" --password=...
 *
 * Without --password a random one is generated and printed once.
 */
class CreateSuperAdmin extends BaseCommand
{
    protected $group       = 'Ibadah Mentoring';
    protected $name        = 'ihm:create-superadmin';
    protected $description = 'Membuat akun super admin pertama (bukan lewat API publik).';
    protected $usage       = 'ihm:create-superadmin --username <username> --name "<nama>" [--password <password>]';

    protected $options = [
        '--username' => 'Username super admin (wajib).',
        '--name'     => 'Nama lengkap super admin (wajib).',
        '--password' => 'Password. Bila kosong, password acak dibuat dan ditampilkan sekali.',
    ];

    public function run(array $params)
    {
        $username = (string) (CLI::getOption('username') ?? '');
        $name     = (string) (CLI::getOption('name') ?? '');
        $password = (string) (CLI::getOption('password') ?? '');

        if ($username === '' || $name === '') {
            CLI::error('--username dan --name wajib diisi.');
            CLI::write('Contoh: php spark ihm:create-superadmin --username admin --name "Admin Utama"');

            return EXIT_USER_INPUT;
        }

        if (! preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
            CLI::error('Username 3-64 karakter, hanya huruf, angka, titik, garis bawah, atau tanda hubung.');

            return EXIT_USER_INPUT;
        }

        $db = db_connect();

        if ($db->table('users')->where('username', $username)->countAllResults() > 0) {
            CLI::error(sprintf('Username "%s" sudah dipakai.', $username));

            return EXIT_ERROR;
        }

        $generated = false;

        if ($password === '') {
            $password  = PasswordService::generateTemporary();
            $generated = true;
        } else {
            $errors = PasswordService::validateNewPassword($password);

            if ($errors !== []) {
                CLI::error(implode(' ', $errors));

                return EXIT_USER_INPUT;
            }
        }

        $now = TimeService::toStorage(TimeService::now());

        $db->table('users')->insert([
            'username'                 => $username,
            'name'                     => $name,
            'role'                     => 'super_admin',
            'gender'                   => null,
            'password_hash'            => PasswordService::hash($password),
            // The installer sets the password directly, so the flag stays off.
            'must_change_password'     => 0,
            'temp_password_expires_at' => null,
            'pending_group_id'         => null,
            'planned_join_date'        => null,
            'deactivated_at'           => null,
            'anonymized_at'            => null,
            'created_at'               => $now,
            'updated_at'               => $now,
        ]);

        $id = (int) $db->insertID();

        (new AuditLogger($db))->log($id, AuditLogger::USER_CREATED, 'user', $id, ['role' => 'super_admin']);

        CLI::write(sprintf('Super admin "%s" dibuat (id %d).', $username, $id), 'green');

        if ($generated) {
            CLI::write('Password (ditampilkan sekali, simpan sekarang):', 'yellow');
            CLI::write($password, 'white');
        }

        return EXIT_SUCCESS;
    }
}
