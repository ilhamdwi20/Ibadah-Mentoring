<?php

namespace App\Commands;

use App\Services\ContentImporter;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Impor konten ibadah ke database server (FR-QRN-01..04, FR-CNT-01).
 *
 * Contoh:
 *   php spark ihm:import-content --dataset all \
 *     --verified-by "Nama Verifikator" --tashih-ref "No. Tashih/LPMQ" \
 *     --license-ref "Izin penggunaan data" --version 2026.12.1
 *
 * Dataset quran harus diimpor sebelum dhikr karena butir Al-Ma'tsurat
 * tertentu merujuk ayat Al-Qur'an.
 */
class ImportContent extends BaseCommand
{
    protected $group       = 'Ibadah Mentoring';
    protected $name        = 'ihm:import-content';
    protected $description = 'Impor data kota, Al-Qur\'an (EQuran.id/AlQuran.cloud), dan dzikir ke database server.';
    protected $usage       = 'ihm:import-content --dataset <cities|quran|dhikr|all> --verified-by <nama> --tashih-ref <ref> --license-ref <ref> [--version <versi>] [--without-tafsir] [--without-doa]';

    protected $options = [
        '--dataset'       => 'cities, quran, dhikr, atau all.',
        '--verified-by'   => 'Nama verifikator/tashih (wajib, FR-CNT-01).',
        '--tashih-ref'    => 'Nomor/tanda tashih atau konfirmasi tertulis (wajib).',
        '--license-ref'   => 'Izin/sumber lisensi data (wajib).',
        '--source'        => 'Sumber dataset (opsional; bawaan equran.id).',
        '--version'       => 'Versi dataset (bawaan 1.0.0).',
        '--without-tafsir' => 'Lewati impor tafsir ringkas dari EQuran.id.',
        '--without-doa'   => 'Lewati impor doa dari EQuran.id.',
    ];

    public function run(array $params)
    {
        $dataset    = (string) (CLI::getOption('dataset') ?? 'all');
        $verifiedBy = trim((string) (CLI::getOption('verified-by') ?? ''));
        $tashihRef  = trim((string) (CLI::getOption('tashih-ref') ?? ''));
        $licenseRef = trim((string) (CLI::getOption('license-ref') ?? ''));
        $source     = trim((string) (CLI::getOption('source') ?? 'equran.id'));
        $version    = trim((string) (CLI::getOption('version') ?? '1.0.0'));

        if (! in_array($dataset, ['cities', 'quran', 'dhikr', 'all'], true)) {
            CLI::error('--dataset harus cities, quran, dhikr, atau all.');

            return EXIT_USER_INPUT;
        }

        if ($verifiedBy === '' || $tashihRef === '' || $licenseRef === '') {
            CLI::error('--verified-by, --tashih-ref, dan --license-ref wajib diisi (gerbang rilis konten FR-CNT-01).');

            return EXIT_USER_INPUT;
        }

        $refs = [
            'source'      => $source,
            'license_ref' => $licenseRef,
            'tashih_ref'  => $tashihRef,
            'verified_by' => $verifiedBy,
        ];

        $importer = new ContentImporter();

        $steps = match ($dataset) {
            'all' => ['cities', 'quran', 'dhikr'],
            default => [$dataset],
        };

        try {
            if (in_array('quran', $steps, true) || in_array('dhikr', $steps, true)) {
                // Urutan penting: quran sebelum dhikr.
                if (in_array('dhikr', $steps, true) && ! in_array('quran', $steps, true)) {
                    $count = db_connect()->table('quran_ayahs')->countAllResults();

                    if ($count === 0) {
                        CLI::error('Impor quran lebih dulu sebelum dhikr (seed Al-Ma\'tsurat merujuk ayat).');

                        return EXIT_ERROR;
                    }
                }
            }

            foreach ($steps as $step) {
                if ($step === 'cities') {
                    $result = $importer->importCities($refs, $version);
                    CLI::write(sprintf(
                        'Kota diimpor: %d (checksum %s).',
                        (int) $result['count'],
                        substr((string) $result['checksum'], 0, 12)
                    ), 'green');
                }

                if ($step === 'quran') {
                    $withTafsir = CLI::getOption('without-tafsir') === null;
                    CLI::write('Mengimpor 114 surah dari EQuran.id + peta juz AlQuran.cloud...', 'yellow');
                    $result = $importer->importQuran($refs, $version, $withTafsir);
                    CLI::write(sprintf(
                        'Al-Qur\'an diimpor: %d surah, %d ayat, %d juz (checksum %s).',
                        (int) $result['surahs'],
                        (int) $result['ayahs'],
                        (int) $result['juz'],
                        substr((string) $result['checksum'], 0, 12)
                    ), 'green');
                }

                if ($step === 'dhikr') {
                    $withDoa = CLI::getOption('without-doa') === null;
                    $result  = $importer->importDhikr($refs, $version, $withDoa);
                    CLI::write(sprintf(
                        'Dzikir diimpor: doa %d, matsurat %d, tasbih %d (checksum %s).',
                        (int) $result['counts']['doa'],
                        (int) $result['counts']['matsurat'],
                        (int) $result['counts']['tasbih'],
                        substr((string) $result['checksum'], 0, 12)
                    ), 'green');
                }
            }
        } catch (\Throwable $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        return EXIT_SUCCESS;
    }
}
