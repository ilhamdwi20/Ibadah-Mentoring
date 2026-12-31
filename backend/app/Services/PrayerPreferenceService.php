<?php

namespace App\Services;

use App\Libraries\PrayerTimezones;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Preferensi kota jadwal sholat milik pengguna (FR-PRY-02).
 *
 * Guest menyimpan pilihan kotanya di perangkat; pengguna login menyimpan ke
 * prayer_preferences agar bisa dipulihkan di perangkat lain.
 */
final class PrayerPreferenceService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * PUT /api/v1/me/prayer-preference
     *
     * Body: { "city": "<kode kota>" }
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function set(array $actor, array $payload): array
    {
        $errors = [];

        foreach (array_keys($payload) as $key) {
            if ((string) $key !== 'city') {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        $code = isset($payload['city']) ? trim((string) $payload['city']) : '';

        if ($code === '') {
            $errors['city'] = ['Kode kota wajib diisi.'];
        }

        if ($errors !== []) {
            return $this->validation($errors);
        }

        $city = $this->db->table('cities')->where('code', $code)->get()->getRowArray();

        if ($city === null) {
            return $this->validation(['city' => ['Kota tidak ditemukan.']]);
        }

        $userId = (int) $actor['id'];
        $now    = TimeService::toStorage(TimeService::now());
        $row    = $this->db->table('prayer_preferences')->where('user_id', $userId)->get()->getRowArray();

        if ($row !== null) {
            $this->db->table('prayer_preferences')->where('id', (int) $row['id'])->update([
                'city_id'    => (int) $city['id'],
                'updated_at' => $now,
            ]);
        } else {
            $this->db->table('prayer_preferences')->insert([
                'user_id'    => $userId,
                'city_id'    => (int) $city['id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return [
            'ok'   => true,
            'data' => [
                'city' => $this->presentCity($city),
            ],
        ];
    }

    /**
     * Kota pilihan pengguna (dipakai GET /me), atau null bila belum memilih.
     *
     * @return array<string, mixed>|null
     */
    public function get(int $userId): ?array
    {
        $row = $this->db->table('prayer_preferences')
            ->select('cities.*')
            ->join('cities', 'cities.id = prayer_preferences.city_id')
            ->where('prayer_preferences.user_id', $userId)
            ->get()
            ->getRowArray();

        return $row === null ? null : $this->presentCity($row);
    }

    public function isSet(int $userId): bool
    {
        return $this->db->table('prayer_preferences')->where('user_id', $userId)->countAllResults() > 0;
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

    /**
     * @param array<string, list<string>> $fields
     *
     * @return array{ok: false, error: string, status: int, message: string, fields: array<string, list<string>>}
     */
    private function validation(array $fields): array
    {
        return [
            'ok'      => false,
            'error'   => 'VALIDATION_ERROR',
            'status'  => 422,
            'message' => 'Preferensi kota tidak valid.',
            'fields'  => $fields,
        ];
    }
}
