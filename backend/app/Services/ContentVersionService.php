<?php

namespace App\Services;

use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Gerbang rilis konten (FR-CNT-01, PO-17).
 *
 * Dataset hanya boleh dipublikasikan bila sumber, izin, verifikator, dan
 * tanda tashih/konfirmasi tertulis sudah tercatat. Tanpa itu, baris
 * content_versions tetap draft (published_at NULL) sehingga /meta/version tidak
 * pernah menawarkannya ke perangkat.
 */
final class ContentVersionService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Validasi lengkapnya gerbang rilis sebelum dataset ditulis/impor.
     *
     * @param array{source?: string|null, license_ref?: string|null, tashih_ref?: string|null, verified_by?: string|null, verified_at?: string|null} $refs
     *
     * @return array<string, list<string>>
     */
    public function validateRefs(array $refs): array
    {
        $errors = [];

        foreach ([
            'source'      => ['Sumber dataset wajib dicatat.', $refs['source'] ?? ''],
            'license_ref' => ['Izin/sumber lisensi wajib dicatat.', $refs['license_ref'] ?? ''],
            'tashih_ref'  => ['Tanda tashih atau konfirmasi tertulis wajib dicatat.', $refs['tashih_ref'] ?? ''],
            'verified_by' => ['Nama verifikator wajib dicatat.', $refs['verified_by'] ?? ''],
        ] as $field => [$message, $raw]) {
            $value = trim((string) $raw);

            if ($value === '' || strlen($value) > 255) {
                $errors[$field] = [$message];
            }
        }

        return $errors;
    }

    /**
     * @param array{source?: string|null, license_ref?: string|null, tashih_ref?: string|null, verified_by?: string|null, verified_at?: string|null} $refs
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function publish(string $dataset, string $version, string $checksum, array $refs): array
    {
        $errors = $this->validateRefs($refs);

        if (preg_match('/^[a-z0-9._-]{1,64}$/', $dataset) !== 1) {
            $errors['dataset'] = ['Nama dataset tidak valid.'];
        }

        $version = trim($version);

        if ($version === '' || strlen($version) > 64) {
            $errors['version'] = ['Versi wajib diisi (1-64 karakter).'];
        }

        if (preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
            $errors['checksum'] = ['Checksum harus SHA-256 hex 64 karakter.'];
        }

        if ($errors !== []) {
            return [
                'ok'      => false,
                'error'   => 'CONTENT_RELEASE_BLOCKED',
                'status'  => 422,
                'message' => 'Dataset belum memenuhi gerbang rilis konten.',
                'fields'  => $errors,
            ];
        }

        $source     = trim((string) ($refs['source'] ?? ''));
        $licenseRef = trim((string) ($refs['license_ref'] ?? ''));
        $tashihRef  = trim((string) ($refs['tashih_ref'] ?? ''));
        $verifiedBy = trim((string) ($refs['verified_by'] ?? ''));

        $now        = TimeService::toStorage(TimeService::now());
        $verifiedAt = trim((string) ($refs['verified_at'] ?? ''));

        if ($verifiedAt === '') {
            $verifiedAt = $now;
        }

        $row = [
            'dataset'      => $dataset,
            'version'      => $version,
            'checksum'     => $checksum,
            'license_ref'  => $licenseRef,
            'tashih_ref'   => $tashihRef,
            'source'       => $source,
            'verified_by'  => $verifiedBy,
            'verified_at'  => $verifiedAt,
            'published_at' => $now,
            'updated_at'   => $now,
        ];

        $existing = $this->db->table('content_versions')->where('dataset', $dataset)->get()->getRowArray();

        if ($existing !== null) {
            $this->db->table('content_versions')->where('id', (int) $existing['id'])->update($row);
            $id = (int) $existing['id'];
        } else {
            $row['created_at'] = $now;
            $this->db->table('content_versions')->insert($row);
            $id = (int) $this->db->insertID();
        }

        return [
            'ok'   => true,
            'data' => $this->present((array) $this->db->table('content_versions')->where('id', $id)->get()->getRowArray()),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function published(string $dataset): ?array
    {
        $row = $this->db->table('content_versions')
            ->where('dataset', $dataset)
            ->where('published_at IS NOT NULL', null, false)
            ->get()
            ->getRowArray();

        return $row === null ? null : $this->present($row);
    }

    /**
     * @return array<string, array{version: string, checksum: string, published_at: string}>
     */
    public function publishedMap(): array
    {
        $rows = $this->db->table('content_versions')
            ->select('dataset, version, checksum, published_at')
            ->where('published_at IS NOT NULL', null, false)
            ->orderBy('dataset', 'ASC')
            ->get()
            ->getResultArray();

        $datasets = [];

        foreach ($rows as $row) {
            $datasets[(string) $row['dataset']] = [
                'version'      => (string) $row['version'],
                'checksum'     => (string) $row['checksum'],
                'published_at' => (string) $row['published_at'],
            ];
        }

        return $datasets;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'dataset'      => (string) $row['dataset'],
            'version'      => (string) $row['version'],
            'checksum'     => (string) $row['checksum'],
            'source'       => $row['source'] === null ? null : (string) $row['source'],
            'license_ref'  => $row['license_ref'] === null ? null : (string) $row['license_ref'],
            'tashih_ref'   => $row['tashih_ref'] === null ? null : (string) $row['tashih_ref'],
            'verified_by'  => $row['verified_by'] === null ? null : (string) $row['verified_by'],
            'verified_at'  => $row['verified_at'] === null ? null : (string) $row['verified_at'],
            'published_at' => $row['published_at'] === null ? null : (string) $row['published_at'],
        ];
    }
}
