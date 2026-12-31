<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Doa, Al-Ma'tsurat, dan tasbih (FR-QRN-03, 04).
 *
 * Semua butir berasal dari tabel dhikr_items yang diimpor ke server; setiap
 * butir membawa sumber (hadith_source) dan verifikator (verified_by).
 */
final class DhikrService
{
    private const TYPES = ['doa', 'matsurat', 'tasbih'];

    private BaseConnection $db;
    private ContentVersionService $versions;

    public function __construct(?BaseConnection $db = null, ?ContentVersionService $versions = null)
    {
        $this->db       = $db ?? db_connect();
        $this->versions = $versions ?? new ContentVersionService($this->db);
    }

    /**
     * GET /api/v1/content/dhikr?type=&variant=&session=
     *
     * @param array<string, mixed> $query
     *
     * @return array{ok: bool, data?: list<array<string, mixed>>, meta?: array<string, mixed>, error?: string, status?: int, message?: string, fields?: array<string, list<string>>}
     */
    public function list(array $query): array
    {
        $errors = [];
        $type   = isset($query['type']) ? trim((string) $query['type']) : '';
        $variant = isset($query['variant']) ? trim((string) $query['variant']) : '';
        $session = isset($query['session']) ? trim((string) $query['session']) : '';

        if ($type !== '' && ! in_array($type, self::TYPES, true)) {
            $errors['type'] = ['type harus doa, matsurat, atau tasbih.'];
        }

        if (mb_strlen($variant) > 64) {
            $errors['variant'] = ['variant maksimal 64 karakter.'];
        }

        if (mb_strlen($session) > 32) {
            $errors['session'] = ['session maksimal 32 karakter.'];
        }

        if ($errors !== []) {
            return [
                'ok'      => false,
                'error'   => 'VALIDATION_ERROR',
                'status'  => 422,
                'message' => 'Parameter tidak valid.',
                'fields'  => $errors,
            ];
        }

        $builder = $this->db->table('dhikr_items');

        if ($type !== '') {
            $builder->where('type', $type);
        }

        if ($variant !== '') {
            $builder->where('variant', $variant);
        }

        if ($session !== '') {
            $builder->where('session', $session);
        }

        $rows = $builder
            ->orderBy('type', 'ASC')
            ->orderBy('variant', 'ASC')
            ->orderBy('session', 'ASC')
            ->orderBy('order', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $meta = ['total' => count($rows)];
        $version = $this->versions->published('dhikr');

        if ($version !== null) {
            $meta['version']      = $version['version'];
            $meta['checksum']     = $version['checksum'];
            $meta['published_at'] = $version['published_at'];
            $meta['license_ref']  = $version['license_ref'];
            $meta['verified_by']  = $version['verified_by'];
        }

        return [
            'ok'   => true,
            'data' => array_map(fn (array $row): array => [
                'id'          => (int) $row['id'],
                'type'        => (string) $row['type'],
                'variant'     => $row['variant'] === null ? null : (string) $row['variant'],
                'session'     => $row['session'] === null ? null : (string) $row['session'],
                'order'       => (int) $row['order'],
                'title'       => $row['title'] === null ? null : (string) $row['title'],
                'arabic'      => $row['text_arabic'] === null ? null : (string) $row['text_arabic'],
                'translation' => $row['text_translation'] === null ? null : (string) $row['text_translation'],
                'source'      => $row['hadith_source'] === null ? null : (string) $row['hadith_source'],
                'verified_by' => $row['verified_by'] === null ? null : (string) $row['verified_by'],
            ], $rows),
            'meta' => $meta,
        ];
    }
}
