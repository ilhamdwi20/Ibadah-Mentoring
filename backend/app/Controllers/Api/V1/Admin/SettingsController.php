<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Libraries\AuditLogger;
use App\Libraries\TimeService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * /api/v1/admin/settings (FR-PRY-05, BR-18).
 *
 * app_settings is versioned by effective_from and unique on (key, effective_from).
 * A change takes effect from the next cycle: the value used on a date is the
 * row with the latest effective_from that is not in the future (BR-18).
 */
class SettingsController extends BaseApiController
{
    /**
     * Keys the API accepts. SEC-03: unknown keys are rejected.
     *
     * Sumber: PRD Bab 8 "Settings awal". cycle_mode tetap end_on_mentoring dan
     * tidak disimpan sebagai pilihan, jadi tidak ada di daftar ini.
     *
     * @var list<string>
     */
    private const ALLOWED_KEYS = [
        'hijri_offset',
        'halangan_excludes_tilawah',
        'halangan_excludes_matsurat',
        'enable_device_flag',
        'mushaf_total_pages',
    ];

    /**
     * Nilai awal pengaturan (PRD Bab 8 "Settings awal").
     *
     * @var array<string, string|null>
     */
    public const DEFAULTS = [
        'hijri_offset'               => '0',
        'halangan_excludes_tilawah'  => '1',
        'halangan_excludes_matsurat' => '1',
        'enable_device_flag'         => '1',
        'mushaf_total_pages'         => null,
    ];

    /**
     * GET /api/v1/admin/settings
     */
    public function index(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        if (($actor['role'] ?? '') !== 'super_admin') {
            return $this->fail('FORBIDDEN', 'Hanya super admin yang dapat melihat pengaturan.', 403);
        }

        $rows = db_connect()->table('app_settings')
            ->orderBy('key', 'ASC')
            ->orderBy('effective_from', 'DESC')
            ->get()
            ->getResultArray();

        return $this->ok(array_map(static fn (array $r): array => [
            'key'            => $r['key'],
            'value'          => $r['value'],
            'effective_from' => $r['effective_from'],
        ], $rows));
    }

    /**
     * PUT /api/v1/admin/settings
     *
     * Body: { "settings": [ { "key": "hijri_offset", "value": "1", "effective_from": "2027-01-01" } ] }
     */
    public function update(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        if (($actor['role'] ?? '') !== 'super_admin') {
            return $this->fail('FORBIDDEN', 'Hanya super admin yang dapat mengubah pengaturan.', 403);
        }

        $payload  = $this->payload();
        $settings = $payload['settings'] ?? null;

        if (! is_array($settings) || $settings === []) {
            return $this->fail('VALIDATION_ERROR', 'Daftar pengaturan wajib diisi.', 422, [
                'settings' => ['Daftar pengaturan wajib diisi.'],
            ]);
        }

        $errors = [];
        $clean  = [];

        foreach ($settings as $index => $item) {
            if (! is_array($item)) {
                $errors['settings.' . $index] = ['Format pengaturan tidak valid.'];

                continue;
            }

            $key   = (string) ($item['key'] ?? '');
            $value = $item['value'] ?? null;

            if (! in_array($key, self::ALLOWED_KEYS, true)) {
                $errors['settings.' . $index . '.key'] = ['Kunci pengaturan tidak dikenal.'];

                continue;
            }

            $effectiveFrom = (string) ($item['effective_from'] ?? TimeService::today(config('Auth')->defaultTimezone));
            $parsed        = \DateTimeImmutable::createFromFormat('Y-m-d', $effectiveFrom);

            if ($parsed === false || $parsed->format('Y-m-d') !== $effectiveFrom) {
                $errors['settings.' . $index . '.effective_from'] = ['Tanggal berlaku harus berformat YYYY-MM-DD.'];

                continue;
            }

            // BR-18: perubahan tidak boleh mengubah periode/siklus yang sudah
            // berjalan, dan tanggal berlaku tidak boleh mundur ke masa lalu.
            $today = TimeService::today(config('Auth')->defaultTimezone);

            if ($effectiveFrom < $today) {
                $errors['settings.' . $index . '.effective_from'] = ['Tanggal berlaku tidak boleh di masa lalu.'];

                continue;
            }

            $insideRunningCycle = db_connect()->table('cycles')
                ->where('start_date <=', $effectiveFrom)
                ->where('end_date >=', $effectiveFrom)
                ->countAllResults() > 0;

            if ($insideRunningCycle) {
                $errors['settings.' . $index . '.effective_from'] = ['Tanggal berlaku berada di dalam siklus yang sedang berjalan; pilih tanggal setelah siklus berakhir.'];

                continue;
            }

            if (! is_string($value) && ! is_int($value)) {
                $errors['settings.' . $index . '.value'] = ['Nilai pengaturan harus berupa teks atau bilangan bulat.'];

                continue;
            }

            if ($key === 'hijri_offset' && ! in_array((string) $value, ['-1', '0', '1'], true)) {
                $errors['settings.' . $index . '.value'] = ['hijri_offset harus -1, 0, atau 1.'];

                continue;
            }

            if (in_array($key, ['halangan_excludes_tilawah', 'halangan_excludes_matsurat', 'enable_device_flag'], true)
                && ! in_array((string) $value, ['0', '1'], true)) {
                $errors['settings.' . $index . '.value'] = [sprintf('%s harus 0 atau 1.', $key)];

                continue;
            }

            if ($key === 'mushaf_total_pages') {
                $rawPages = is_int($value) ? (string) $value : trim($value);

                if (preg_match('/^[1-9]\d*$/', $rawPages) !== 1 || (int) $rawPages > 2000) {
                    $errors['settings.' . $index . '.value'] = ['mushaf_total_pages harus bilangan bulat 1-2000.'];

                    continue;
                }

                $value = (string) (int) $rawPages;
            }

            $clean[] = [
                'key'            => $key,
                'value'          => (string) $value,
                'effective_from' => $effectiveFrom,
            ];
        }

        if ($errors !== []) {
            return $this->fail('VALIDATION_ERROR', 'Pengaturan tidak valid.', 422, $errors);
        }

        $db  = db_connect();
        $now = TimeService::toStorage(TimeService::now());

        $db->transBegin();

        try {
            foreach ($clean as $setting) {
                $existing = $db->table('app_settings')
                    ->where('key', $setting['key'])
                    ->where('effective_from', $setting['effective_from'])
                    ->get()
                    ->getRowArray();

                if ($existing !== null) {
                    $db->table('app_settings')->where('id', (int) $existing['id'])->update([
                        'value'      => $setting['value'],
                        'updated_at' => $now,
                    ]);

                    continue;
                }

                $db->table('app_settings')->insert([
                    'key'            => $setting['key'],
                    'value'          => $setting['value'],
                    'effective_from' => $setting['effective_from'],
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();

            throw $e;
        }

        $audit = new AuditLogger();

        foreach ($clean as $setting) {
            $audit->log((int) $actor['id'], AuditLogger::SETTING_CHANGED, 'app_setting', $setting['key'], [
                'effective_from' => $setting['effective_from'],
            ]);
        }

        return $this->ok(array_map(static fn (array $s): array => [
            'key'            => $s['key'],
            'value'          => $s['value'],
            'effective_from' => $s['effective_from'],
        ], $clean));
    }
}
