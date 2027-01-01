<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Reader Al-Qur'an (FR-QRN-01, 02, 09).
 *
 * Teks Arab dan terjemah Indonesia berasal dari dataset yang diimpor dari
 * EQuran.id ke database server (bukan panggilan runtime ke penyedia). Pembagian
 * juz memakai pemetaan AlQuran.cloud yang dicatat di content_versions
 * (dataset quran_juz).
 */
final class QuranService
{
    public const SOURCE = 'equran.id';
    public const JUZ_SOURCE = 'alquran.cloud';

    private BaseConnection $db;
    private ContentVersionService $versions;

    public function __construct(?BaseConnection $db = null, ?ContentVersionService $versions = null)
    {
        $this->db       = $db ?? db_connect();
        $this->versions = $versions ?? new ContentVersionService($this->db);
    }

    /**
     * GET /api/v1/quran/surahs
     *
     * @return array{ok: bool, data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function surahs(): array
    {
        $rows = $this->db->table('quran_surahs')->orderBy('nomor', 'ASC')->get()->getResultArray();

        return [
            'ok'   => true,
            'data' => array_map(fn (array $row): array => $this->presentSurah($row), $rows),
            'meta' => $this->datasetMeta('quran', ['source' => self::SOURCE, 'total' => count($rows)]),
        ];
    }

    /**
     * GET /api/v1/quran/surahs/{nomor}
     *
     * @return array{ok: bool, data?: array<string, mixed>, meta?: array<string, mixed>, error?: string, status?: int, message?: string, fields?: array<string, list<string>>}
     */
    public function surah(string $id): array
    {
        if (preg_match('/^\d{1,3}$/', $id) !== 1) {
            return $this->notFound('Surah tidak ditemukan.', 'SURAH_NOT_FOUND');
        }

        $nomor = (int) $id;

        if ($nomor < 1 || $nomor > 114) {
            return $this->notFound('Surah tidak ditemukan.', 'SURAH_NOT_FOUND');
        }

        $row = $this->db->table('quran_surahs')->where('nomor', $nomor)->get()->getRowArray();

        if ($row === null) {
            return $this->notFound('Surah tidak ditemukan.', 'SURAH_NOT_FOUND');
        }

        $ayahRows = $this->db->table('quran_ayahs')
            ->where('surah', $nomor)
            ->orderBy('ayah', 'ASC')
            ->get()
            ->getResultArray();

        $surah = $this->presentSurah($row);
        $surah['ayahs'] = array_map(fn (array $ayah): array => $this->presentAyah($ayah), $ayahRows);

        return [
            'ok'   => true,
            'data' => $surah,
            'meta' => $this->datasetMeta('quran', [
                'source'     => self::SOURCE,
                'ayah_count' => count($ayahRows),
            ]),
        ];
    }

    /**
     * GET /api/v1/quran/juz/{n}
     *
     * @return array{ok: bool, data?: array<string, mixed>, meta?: array<string, mixed>, error?: string, status?: int, message?: string, fields?: array<string, string|list<string>>}
     */
    public function juz(string $id): array
    {
        if (preg_match('/^\d{1,2}$/', $id) !== 1 || (int) $id < 1 || (int) $id > 30) {
            return [
                'ok'      => false,
                'error'   => 'VALIDATION_ERROR',
                'status'  => 422,
                'message' => 'Nomor juz harus 1 sampai 30.',
                'fields'  => ['juz' => ['Nomor juz harus 1 sampai 30.']],
            ];
        }

        $juz  = (int) $id;
        $rows = $this->db->table('quran_ayahs')
            ->where('juz', $juz)
            ->orderBy('surah', 'ASC')
            ->orderBy('ayah', 'ASC')
            ->get()
            ->getResultArray();

        if ($rows === []) {
            return $this->notFound('Data juz belum tersedia.', 'JUZ_NOT_FOUND');
        }

        $surahNames = [];

        foreach ($this->db->table('quran_surahs')->select('nomor, name')->get()->getResultArray() as $surah) {
            $surahNames[(int) $surah['nomor']] = (string) $surah['name'];
        }

        $ayahs = [];

        foreach ($rows as $row) {
            $item = $this->presentAyah($row);
            $item['surah_name'] = $surahNames[(int) $row['surah']] ?? null;
            $ayahs[] = $item;
        }

        $meta = $this->datasetMeta('quran', [
            'source'     => self::SOURCE,
            'juz_source' => self::JUZ_SOURCE,
            'juz'        => $juz,
            'ayah_count' => count($ayahs),
            'start'      => [
                'surah' => $ayahs[0]['surah'],
                'ayah'  => $ayahs[0]['ayah'],
            ],
            'end'        => [
                'surah' => $ayahs[count($ayahs) - 1]['surah'],
                'ayah'  => $ayahs[count($ayahs) - 1]['ayah'],
            ],
        ]);

        $juzVersion = $this->versions->published('quran_juz');

        if ($juzVersion !== null) {
            $meta['juz_version']  = $juzVersion['version'];
            $meta['juz_checksum'] = $juzVersion['checksum'];
        }

        return [
            'ok'   => true,
            'data' => [
                'juz'   => $juz,
                'ayahs' => $ayahs,
            ],
            'meta' => $meta,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentSurah(array $row): array
    {
        return [
            'nomor'       => (int) $row['nomor'],
            'name'        => (string) $row['name'],
            'arabic_name' => $row['arabic_name'] === null ? null : (string) $row['arabic_name'],
            'translation' => $row['translation'] === null ? null : (string) $row['translation'],
            'ayah_count'  => (int) $row['ayah_count'],
            'revelation'  => $row['revelation'] === null ? null : (string) $row['revelation'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentAyah(array $row): array
    {
        return [
            'surah'       => (int) $row['surah'],
            'ayah'        => (int) $row['ayah'],
            'arabic'      => (string) $row['text_arabic'],
            'translation' => (string) $row['text_translation'],
            'latin'       => $row['latin'] === null ? null : (string) $row['latin'],
            'tafsir'      => $row['tafsir'] === null ? null : (string) $row['tafsir'],
            'juz'         => $row['juz'] === null ? null : (int) $row['juz'],
            'page'        => $row['page'] === null ? null : (int) $row['page'],
            'tajwid'      => $row['tajwid'] === null ? null : (string) $row['tajwid'],
            'audio_url'   => $row['audio_url'] === null ? null : (string) $row['audio_url'],
        ];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function datasetMeta(string $dataset, array $extra = []): array
    {
        $meta = $extra;
        $version = $this->versions->published($dataset);

        if ($version !== null) {
            $meta['version']       = $version['version'];
            $meta['checksum']      = $version['checksum'];
            $meta['published_at']  = $version['published_at'];
            $meta['license_ref']   = $version['license_ref'];
            $meta['verified_by']   = $version['verified_by'];
        }

        return $meta;
    }

    /**
     * @return array{ok: false, error: string, status: int, message: string}
     */
    private function notFound(string $message, string $code): array
    {
        return [
            'ok'      => false,
            'error'   => $code,
            'status'  => 404,
            'message' => $message,
        ];
    }
}
