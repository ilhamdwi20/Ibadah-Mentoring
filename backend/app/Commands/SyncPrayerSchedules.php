<?php

namespace App\Commands;

use App\Libraries\TimeService;
use App\Services\PrayerScheduleService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Sinkronisasi cache jadwal sholat EQuran.id (FR-PRY-01/03).
 *
 * Contoh:
 *   php spark ihm:sync-prayer-schedules                 # semua kota, bulan ini & depan
 *   php spark ihm:sync-prayer-schedules --month 2026-12 --city c950c3611e470
 */
class SyncPrayerSchedules extends BaseCommand
{
    protected $group       = 'Ibadah Mentoring';
    protected $name        = 'ihm:sync-prayer-schedules';
    protected $description = 'Menyegarkan cache jadwal sholat bulan ini dan bulan depan dari EQuran.id.';
    protected $usage       = 'ihm:sync-prayer-schedules [--month <YYYY-MM>] [--city <kode>]';

    protected $options = [
        '--month' => 'Satu bulan tertentu (YYYY-MM). Bila kosong: bulan ini dan bulan depan.',
        '--city'  => 'Kode kota tertentu. Bila kosong: semua kota.',
    ];

    public function run(array $params)
    {
        $db      = db_connect();
        $month   = trim((string) (CLI::getOption('month') ?? ''));
        $cityCode = trim((string) (CLI::getOption('city') ?? ''));

        if ($month !== '' && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            CLI::error('--month harus berformat YYYY-MM.');

            return EXIT_USER_INPUT;
        }

        $builder = $db->table('cities')->orderBy('province', 'ASC')->orderBy('name', 'ASC');

        if ($cityCode !== '') {
            $builder->where('code', $cityCode);
        }

        $cities = $builder->get()->getResultArray();

        if ($cities === []) {
            CLI::error('Kota tidak ditemukan. Impor kota lebih dulu: php spark ihm:import-content --dataset cities ...');

            return EXIT_ERROR;
        }

        if ($month !== '') {
            $months = [$month];
        } else {
            $today = TimeService::today((string) config('Auth')->defaultTimezone);
            $base  = new DateTimeImmutable($today . '-01', new DateTimeZone('UTC'));
            $months = [
                $base->format('Y-m'),
                $base->modify('+1 month')->format('Y-m'),
            ];
        }

        $service = new PrayerScheduleService();
        $ok      = 0;
        $failed  = [];

        foreach ($cities as $city) {
            foreach ($months as $targetMonth) {
                $result = $service->refreshMonth($city, $targetMonth);

                if ($result['ok']) {
                    $ok++;
                } else {
                    $failed[] = sprintf('%s/%s: %s', (string) $city['code'], $targetMonth, (string) ($result['message'] ?? 'gagal'));
                }
            }
        }

        CLI::write(sprintf('Cache jadwal disegarkan: %d berhasil, %d gagal.', $ok, count($failed)), $failed === [] ? 'green' : 'yellow');

        foreach ($failed as $line) {
            CLI::write(' - ' . $line, 'red');
        }

        return $failed === [] ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
