<?php

namespace App\Commands;

use App\Services\AttendanceReportService;
use App\Services\YaumiyahReportService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * BR-18: pembekuan laporan harian.
 *
 * Cron menjalankan ini sekali sehari:
 *
 *   php spark ihm:freeze-reports
 *
 * Semua periode yaumiyah yang sudah memenuhi syarat Final (siklus, bulanan,
 * tahunan) dibekukan sebagai snapshot. Menjalankan dua kali tidak menggandakan
 * snapshot; koreksi data setelah Final membuat versi baru berlabel
 * "Final (dikoreksi)".
 */
class FreezeReports extends BaseCommand
{
    protected $group       = 'Ibadah Mentoring';
    protected $name        = 'ihm:freeze-reports';
    protected $description = 'Membekukan snapshot laporan periode yaumiyah yang sudah Final.';
    protected $usage       = 'ihm:freeze-reports';

    public function run(array $params)
    {
        $result = (new YaumiyahReportService())->freezeDue();
        $attendance = (new AttendanceReportService())->freezeDue();

        CLI::write(sprintf(
            'Periode yaumiyah diperiksa: %d, snapshot baru: %d.',
            $result['periods'],
            $result['snapshots']
        ));

        CLI::write(sprintf(
            'Periode kehadiran diperiksa: %d, snapshot baru: %d.',
            $attendance['periods'],
            $attendance['snapshots']
        ));

        return EXIT_SUCCESS;
    }
}
