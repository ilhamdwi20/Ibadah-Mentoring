<?php

namespace App\Commands;

use App\Services\AttendanceService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * FR-MNT-05: finalisasi otomatis sesi yang lewat grace_end_at.
 *
 * Cron menjalankan ini berkala (mis. tiap 5 menit):
 *
 *   php spark ihm:finalize-sessions
 *
 * Peserta yang belum berstatus menjadi Alpa dengan alasan tetap. Menjalankan
 * dua kali tidak menggandakan: baris yang sudah ada tidak disentuh lagi.
 */
class FinalizeSessions extends BaseCommand
{
    protected $group       = 'Ibadah Mentoring';
    protected $name        = 'ihm:finalize-sessions';
    protected $description = 'Menutup sesi yang lewat grace_end_at dan menandai Alpa.';
    protected $usage       = 'ihm:finalize-sessions';

    public function run(array $params)
    {
        $result = (new AttendanceService())->finalizeDueSessions();

        CLI::write(sprintf(
            'Sesi ditutup: %d, baris Alpa dibuat: %d.',
            $result['sessions'],
            $result['created']
        ), 'green');

        return EXIT_SUCCESS;
    }
}
