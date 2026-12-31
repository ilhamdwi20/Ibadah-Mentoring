<?php

namespace App\Services;

use App\Libraries\JsonHttpClient;
use App\Libraries\PrayerTimezones;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Jadwal sholat (FR-PRY-01..03, PO-22).
 *
 * Sumber: API jadwal shalat EQuran.id (metode Kemenag RI / Bimas Islam).
 * Server menyimpan hasilnya di prayer_schedules_cache; PWA membaca dari API
 * kita sendiri, bukan hotlink ke EQuran.id. Bila penyedia gagal dan cache
 * tersedia, jawaban memakai cache dengan meta.stale = true dan pemberitahuan
 * "Menampilkan jadwal tersimpan."
 */
final class PrayerScheduleService
{
    public const PROVIDER_URL = 'https://equran.id/api/v2/shalat';
    public const NOTICE_CACHED = 'Menampilkan jadwal tersimpan.';

    /**
     * Cache yang lengkap dipakai ulang; setelah umur ini server mencoba
     * menyegarkan diam-diam ke penyedia.
     */
    private const REFRESH_AFTER_SECONDS = 24 * 3600;

    private BaseConnection $db;
    private JsonHttpClient $http;

    public function __construct(?BaseConnection $db = null, ?JsonHttpClient $http = null)
    {
        $this->db   = $db ?? db_connect();
        $this->http = $http ?? new JsonHttpClient();
    }

    /**
     * GET /api/v1/cities (FR-PRY-01/02).
     *
     * @param array<string, mixed> $query
     *
     * @return array{ok: bool, data?: list<array<string, mixed>>, meta?: array<string, mixed>, error?: string, status?: int, message?: string}
     */
    public function cities(array $query = []): array
    {
        $province = isset($query['province']) ? trim((string) $query['province']) : '';
        $builder  = $this->db->table('cities')->orderBy('province', 'ASC')->orderBy('name', 'ASC');

        if ($province !== '') {
            $builder->where('province', $province);
        }

        $rows = $builder->get()->getResultArray();

        $provinces = $this->db->table('cities')
            ->select('province')
            ->distinct()
            ->orderBy('province', 'ASC')
            ->get()
            ->getResultArray();

        return [
            'ok'   => true,
            'data' => array_map(fn (array $row): array => $this->presentCity($row), $rows),
            'meta' => [
                'total'     => count($rows),
                'provinces' => array_map(static fn (array $row): string => (string) $row['province'], $provinces),
                'source'    => 'equran.id',
            ],
        ];
    }

    /**
     * GET /api/v1/prayer-schedules?city=KODE&month=YYYY-MM
     *
     * @param array<string, mixed> $query
     *
     * @return array{ok: bool, data?: array<string, mixed>, meta?: array<string, mixed>, error?: string, status?: int, message?: string, fields?: array<string, list<string>>}
     */
    public function schedule(array $query): array
    {
        $code = isset($query['city']) ? trim((string) $query['city']) : '';

        if ($code === '') {
            return $this->validation(['city' => ['Kode kota wajib diisi.']]);
        }

        $city = $this->db->table('cities')->where('code', $code)->get()->getRowArray();

        if ($city === null) {
            return [
                'ok'      => false,
                'error'   => 'CITY_NOT_FOUND',
                'status'  => 404,
                'message' => 'Kota tidak ditemukan.',
            ];
        }

        $month = isset($query['month']) ? trim((string) $query['month']) : '';

        if ($month === '') {
            $month = substr(TimeService::today((string) $city['timezone']), 0, 7);
        }

        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $matches) !== 1) {
            return $this->validation(['month' => ['month harus berformat YYYY-MM.']]);
        }

        $year = (int) $matches[1];

        if ($year < 2020 || $year > 2100) {
            return $this->validation(['month' => ['Tahun di luar jangkauan (2020-2100).']]);
        }

        $monthStart = $month . '-01';
        $monthEnd   = $month . '-' . sprintf('%02d', $this->daysInMonth($year, (int) $matches[2]));

        $cached = $this->cachedDays((int) $city['id'], $monthStart, $monthEnd);
        $needed = $this->daysInMonth($year, (int) $matches[2]);
        $now    = TimeService::now();

        $isComplete = count($cached) >= $needed;
        $isFresh    = false;

        if ($cached !== []) {
            $fetchedAt = TimeService::fromStorage((string) $cached[0]['fetched_at']);
            $isFresh   = ($now->getTimestamp() - $fetchedAt->getTimestamp()) < self::REFRESH_AFTER_SECONDS;
        }

        if ($isComplete && $isFresh) {
            return $this->scheduleResponse($city, $month, $cached, false, true, (string) $cached[0]['fetched_at']);
        }

        try {
            $days = $this->fetchProvider($city, $month);
            $this->storeDays((int) $city['id'], $days);
            $fresh = $this->cachedDays((int) $city['id'], $monthStart, $monthEnd);

            return $this->scheduleResponse($city, $month, $fresh, false, false, TimeService::toStorage($now));
        } catch (\Throwable $e) {
            if ($cached !== []) {
                return $this->scheduleResponse(
                    $city,
                    $month,
                    $cached,
                    true,
                    true,
                    (string) $cached[0]['fetched_at']
                );
            }

            return [
                'ok'      => false,
                'error'   => 'PRAYER_PROVIDER_UNAVAILABLE',
                'status'  => 502,
                'message' => 'Jadwal sholat belum tersedia dan penyedia sedang tidak dapat dihubungi.',
            ];
        }
    }

    /**
     * Simpan/segarkan satu bulan untuk satu kota (dipakai command sync dan test).
     *
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, status?: int, message?: string}
     */
    public function refreshMonth(array $city, string $month): array
    {
        $monthStart = $month . '-01';
        [$year, $monthNumber] = array_map('intval', explode('-', $month));
        $monthEnd = $month . '-' . sprintf('%02d', $this->daysInMonth($year, $monthNumber));

        try {
            $days = $this->fetchProvider($city, $month);
            $this->storeDays((int) $city['id'], $days);
            $stored = $this->cachedDays((int) $city['id'], $monthStart, $monthEnd);

            return [
                'ok'   => true,
                'data' => [
                    'city' => $this->presentCity($city),
                    'month' => $month,
                    'days'  => count($stored),
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'error'   => 'PRAYER_PROVIDER_UNAVAILABLE',
                'status'  => 502,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param array<string, mixed> $city
     *
     * @return list<array{date: string, imsak: ?string, fajr: ?string, sunrise: ?string, dhuhr: ?string, asr: ?string, maghrib: ?string, isha: ?string}>
     */
    private function fetchProvider(array $city, string $month): array
    {
        [$year, $monthNumber] = array_map('intval', explode('-', $month));

        $response = $this->http->get(self::PROVIDER_URL, [
            'provinsi' => (string) $city['province'],
            'kabkota'  => (string) $city['name'],
            'bulan'    => $monthNumber,
            'tahun'    => $year,
        ]);

        $jadwal = $response['data']['jadwal'] ?? null;

        if (! is_array($jadwal) || $jadwal === []) {
            throw new RuntimeException('Respons jadwal sholat dari penyedia tidak lengkap.');
        }

        $days = [];

        foreach ($jadwal as $item) {
            if (! is_array($item)) {
                continue;
            }

            $date = (string) ($item['tanggal_lengkap'] ?? '');

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                $tanggal = (int) ($item['tanggal'] ?? 0);

                if ($tanggal < 1 || $tanggal > 31) {
                    continue;
                }

                $date = sprintf('%04d-%02d-%02d', $year, $monthNumber, $tanggal);
            }

            $days[] = [
                'date'    => $date,
                'imsak'   => $this->time($item['imsak'] ?? null),
                'fajr'    => $this->time($item['subuh'] ?? null),
                'sunrise' => $this->time($item['terbit'] ?? null),
                'dhuhr'   => $this->time($item['dzuhur'] ?? null),
                'asr'     => $this->time($item['ashar'] ?? null),
                'maghrib' => $this->time($item['maghrib'] ?? null),
                'isha'    => $this->time($item['isya'] ?? null),
            ];
        }

        if ($days === []) {
            throw new RuntimeException('Jadwal sholat dari penyedia tidak memuat hari yang valid.');
        }

        usort($days, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return $days;
    }

    private function time($value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $value, $matches) === 1) {
            return substr($value, 0, 5);
        }

        return null;
    }

    /**
     * @param list<array{date: string, imsak: ?string, fajr: ?string, sunrise: ?string, dhuhr: ?string, asr: ?string, maghrib: ?string, isha: ?string}> $days
     */
    private function storeDays(int $cityId, array $days): void
    {
        $now = TimeService::toStorage(TimeService::now());

        $existing = $this->db->table('prayer_schedules_cache')
            ->select('id, date')
            ->where('city_id', $cityId)
            ->where('date >=', $days[0]['date'])
            ->where('date <=', $days[count($days) - 1]['date'])
            ->get()
            ->getResultArray();

        $byDate = [];

        foreach ($existing as $row) {
            $byDate[(string) $row['date']] = (int) $row['id'];
        }

        $this->db->transBegin();

        try {
            foreach ($days as $day) {
                $payload = [
                    'imsak'      => $day['imsak'],
                    'fajr'       => $day['fajr'],
                    'sunrise'    => $day['sunrise'],
                    'dhuhr'      => $day['dhuhr'],
                    'asr'        => $day['asr'],
                    'maghrib'    => $day['maghrib'],
                    'isha'       => $day['isha'],
                    'source'     => 'equran.id',
                    'fetched_at' => $now,
                    'updated_at' => $now,
                ];

                if (isset($byDate[$day['date']])) {
                    $this->db->table('prayer_schedules_cache')
                        ->where('id', $byDate[$day['date']])
                        ->update($payload);

                    continue;
                }

                $this->db->table('prayer_schedules_cache')->insert($payload + [
                    'city_id'    => $cityId,
                    'date'       => $day['date'],
                    'created_at' => $now,
                ]);
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cachedDays(int $cityId, string $from, string $to): array
    {
        return $this->db->table('prayer_schedules_cache')
            ->where('city_id', $cityId)
            ->where('date >=', $from)
            ->where('date <=', $to)
            ->orderBy('date', 'ASC')
            ->get()
            ->getResultArray();
    }

    /**
     * @param array<string, mixed> $city
     * @param list<array<string, mixed>> $rows
     *
     * @return array{ok: bool, data: array<string, mixed>, meta: array<string, mixed>}
     */
    private function scheduleResponse(array $city, string $month, array $rows, bool $stale, bool $cachedSource, string $fetchedAt): array
    {
        return [
            'ok'   => true,
            'data' => [
                'city'  => $this->presentCity($city),
                'month' => $month,
                'days'  => array_map(static fn (array $row): array => [
                    'date'    => (string) $row['date'],
                    'imsak'   => $row['imsak'] === null ? null : (string) $row['imsak'],
                    'fajr'    => $row['fajr'] === null ? null : (string) $row['fajr'],
                    'sunrise' => $row['sunrise'] === null ? null : (string) $row['sunrise'],
                    'dhuhr'   => $row['dhuhr'] === null ? null : (string) $row['dhuhr'],
                    'asr'     => $row['asr'] === null ? null : (string) $row['asr'],
                    'maghrib' => $row['maghrib'] === null ? null : (string) $row['maghrib'],
                    'isha'    => $row['isha'] === null ? null : (string) $row['isha'],
                    'source'  => (string) $row['source'],
                ], $rows),
            ],
            'meta' => [
                'provider'   => 'equran.id',
                'source'     => $cachedSource ? 'cache' : 'provider',
                'cached'     => $cachedSource,
                'stale'      => $stale,
                'fetched_at' => $fetchedAt,
                'notice'     => $stale ? self::NOTICE_CACHED : null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentCity(array $row): array
    {
        return [
            'id'       => (int) $row['id'],
            'code'     => (string) $row['code'],
            'province' => (string) $row['province'],
            'name'     => (string) $row['name'],
            'timezone' => (string) $row['timezone'],
            'zone'     => PrayerTimezones::zoneLabel((string) $row['timezone']),
        ];
    }

    private function daysInMonth(int $year, int $month): int
    {
        return (int) (new DateTimeImmutable(
            sprintf('%04d-%02d-01', $year, $month),
            new DateTimeZone('UTC')
        ))->format('t');
    }

    /**
     * @param array<string, string|list<string>> $fields
     *
     * @return array{ok: false, error: string, status: int, message: string, fields: array<string, string|list<string>>}
     */
    private function validation(array $fields): array
    {
        return [
            'ok'      => false,
            'error'   => 'VALIDATION_ERROR',
            'status'  => 422,
            'message' => 'Parameter tidak valid.',
            'fields'  => $fields,
        ];
    }
}
