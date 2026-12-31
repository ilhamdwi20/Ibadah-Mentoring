<?php

namespace App\Services;

use App\Libraries\JsonHttpClient;
use App\Libraries\PrayerTimezones;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/**
 * Impor konten dari penyedia ke database server (FR-QRN-01..04, PO-17).
 *
 * Semua dataset wajib melewati gerbang rilis ContentVersionService (sumber,
 * izin, tanda tashih, verifikator) sebelum dipublikasikan. PWA tidak pernah
 * memanggil EQuran.id atau AlQuran.cloud saat runtime.
 */
final class ContentImporter
{
    public const EQURAN_BASE = 'https://equran.id';
    public const ALQURAN_BASE = 'https://api.alquran.cloud';

    private BaseConnection $db;
    private JsonHttpClient $http;
    private ContentVersionService $versions;

    public function __construct(?BaseConnection $db = null, ?JsonHttpClient $http = null)
    {
        $this->db       = $db ?? db_connect();
        $this->http     = $http ?? new JsonHttpClient();
        $this->versions = new ContentVersionService($this->db);
    }

    /**
     * Impor seluruh provinsi dan kabupaten/kota dari EQuran.id + zona waktu.
     *
     * @param array<string, mixed> $refs
     *
     * @return array<string, mixed>
     */
    public function importCities(array $refs, string $version = '1.0.0'): array
    {
        $this->assertRefs($refs);

        $provincesResponse = $this->http->get(self::EQURAN_BASE . '/api/v2/shalat/provinsi');
        $provinces         = $provincesResponse['data'] ?? null;

        if (! is_array($provinces) || $provinces === []) {
            throw new RuntimeException('Daftar provinsi dari EQuran.id kosong.');
        }

        $rows = [];

        foreach ($provinces as $provinceRaw) {
            $province = trim((string) $provinceRaw);

            if ($province === '') {
                continue;
            }

            $citiesResponse = $this->http->get(self::EQURAN_BASE . '/api/v2/shalat/kabkota', [
                'provinsi' => $province,
            ]);
            $cities = $citiesResponse['data'] ?? null;

            if (! is_array($cities)) {
                throw new RuntimeException(sprintf('Daftar kabupaten/kota untuk %s tidak valid.', $province));
            }

            $timezone = PrayerTimezones::forProvince($province);

            foreach ($cities as $cityRaw) {
                $name = trim((string) $cityRaw);

                if ($name === '') {
                    continue;
                }

                $rows[] = [
                    'code'     => 'c' . substr(hash('sha256', $province . '|' . $name), 0, 12),
                    'province' => $province,
                    'name'     => $name,
                    'timezone' => $timezone,
                ];
            }
        }

        if ($rows === []) {
            throw new RuntimeException('Tidak ada kabupaten/kota yang berhasil diimpor.');
        }

        usort($rows, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));
        $checksum = $this->checksum($rows);
        $now      = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $existing = [];

            foreach ($this->db->table('cities')->select('id, code')->get()->getResultArray() as $row) {
                $existing[(string) $row['code']] = (int) $row['id'];
            }

            foreach ($rows as $row) {
                if (isset($existing[$row['code']])) {
                    $this->db->table('cities')->where('id', $existing[$row['code']])->update([
                        'province'   => $row['province'],
                        'name'       => $row['name'],
                        'timezone'   => $row['timezone'],
                        'updated_at' => $now,
                    ]);

                    continue;
                }

                $this->db->table('cities')->insert($row + [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $published = $this->publishOrFail('cities', $version, $checksum, $this->withSource($refs, 'equran.id (wilayah)'));

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return [
            'ok'        => true,
            'dataset'   => 'cities',
            'version'   => $version,
            'checksum'  => $checksum,
            'count'     => count($rows),
            'published' => $published,
        ];
    }

    /**
     * Impor 114 surah / 6236 ayat dari EQuran.id dan peta juz dari AlQuran.cloud.
     *
     * @param array<string, mixed> $refs
     *
     * @return array<string, mixed>
     */
    public function importQuran(array $refs, string $version = '1.0.0', bool $withTafsir = true): array
    {
        $this->assertRefs($refs);

        $metaResponse = $this->http->get(self::ALQURAN_BASE . '/v1/meta');
        $references   = $metaResponse['data']['juzs']['references'] ?? null;

        if (! is_array($references) || count($references) !== 30) {
            throw new RuntimeException('Pemetaan juz dari AlQuran.cloud tidak lengkap (harus 30 juz).');
        }

        $juzRefs = [];

        foreach ($references as $index => $reference) {
            if (! is_array($reference) || ! isset($reference['surah'], $reference['ayah'])) {
                throw new RuntimeException('Referensi juz dari AlQuran.cloud tidak valid.');
            }

            $juzRefs[] = [
                'juz'   => $index + 1,
                'surah' => (int) $reference['surah'],
                'ayah'  => (int) $reference['ayah'],
            ];
        }

        $listResponse = $this->http->get(self::EQURAN_BASE . '/api/v2/surat');
        $list         = $listResponse['data'] ?? null;

        if (! is_array($list) || count($list) !== 114) {
            throw new RuntimeException('Daftar surah dari EQuran.id harus berisi 114 surah.');
        }

        usort($list, static fn (array $a, array $b): int => ((int) ($a['nomor'] ?? 0)) <=> ((int) ($b['nomor'] ?? 0)));

        $surahs   = [];
        $ayahKeys = [];

        foreach ($list as $item) {
            $nomor  = (int) ($item['nomor'] ?? 0);
            $count  = (int) ($item['jumlahAyat'] ?? 0);
            $detail = $this->http->get(self::EQURAN_BASE . '/api/v2/surat/' . $nomor);
            $ayat   = $detail['data']['ayat'] ?? null;

            if ($nomor < 1 || $nomor > 114 || ! is_array($ayat) || count($ayat) !== $count) {
                throw new RuntimeException(sprintf('Detail surah %d tidak lengkap.', $nomor));
            }

            $tafsirByAyah = [];

            if ($withTafsir) {
                $tafsirResponse = $this->http->get(self::EQURAN_BASE . '/api/v2/tafsir/' . $nomor);
                $tafsirRows     = $tafsirResponse['data']['tafsir'] ?? null;

                if (! is_array($tafsirRows)) {
                    throw new RuntimeException(sprintf('Tafsir surah %d tidak tersedia.', $nomor));
                }

                foreach ($tafsirRows as $tafsirRow) {
                    if (is_array($tafsirRow) && isset($tafsirRow['ayat'])) {
                        $tafsirByAyah[(int) $tafsirRow['ayat']] = isset($tafsirRow['teks']) ? (string) $tafsirRow['teks'] : '';
                    }
                }
            }

            $ayahs = [];

            foreach ($ayat as $ayahItem) {
                if (! is_array($ayahItem)) {
                    throw new RuntimeException(sprintf('Data ayat surah %d tidak valid.', $nomor));
                }

                $ayahNumber = (int) ($ayahItem['nomorAyat'] ?? 0);
                $arabic     = trim((string) ($ayahItem['teksArab'] ?? ''));
                $translation = trim((string) ($ayahItem['teksIndonesia'] ?? ''));

                if ($ayahNumber < 1 || $arabic === '' || $translation === '') {
                    throw new RuntimeException(sprintf('Ayat %d:%d tidak lengkap.', $nomor, $ayahNumber));
                }

                $audio    = $ayahItem['audio'] ?? null;
                $audioUrl = null;

                if (is_array($audio) && $audio !== []) {
                    $audioUrl = isset($audio['05']) ? (string) $audio['05'] : (string) reset($audio);
                }

                $ayahs[$ayahNumber] = [
                    'surah'       => $nomor,
                    'ayah'        => $ayahNumber,
                    'arabic'      => $arabic,
                    'translation' => $translation,
                    'latin'       => isset($ayahItem['teksLatin']) ? trim((string) $ayahItem['teksLatin']) : null,
                    'tafsir'      => array_key_exists($ayahNumber, $tafsirByAyah) ? $tafsirByAyah[$ayahNumber] : null,
                    'audio_url'   => $audioUrl,
                ];
                $ayahKeys[] = $nomor . ':' . $ayahNumber;
            }

            ksort($ayahs);

            $surahs[] = [
                'nomor'       => $nomor,
                'name'        => trim((string) ($item['namaLatin'] ?? '')),
                'arabic_name' => isset($item['nama']) ? trim((string) $item['nama']) : null,
                'translation' => isset($item['arti']) ? trim((string) $item['arti']) : null,
                'ayah_count'  => $count,
                'revelation'  => isset($item['tempatTurun']) ? trim((string) $item['tempatTurun']) : null,
                'ayahs'       => array_values($ayahs),
            ];
        }

        $totalAyahs = array_sum(array_map(static fn (array $surah): int => (int) $surah['ayah_count'], $surahs));

        if ($totalAyahs !== 6236) {
            throw new RuntimeException(sprintf('Jumlah ayat harus 6236, ditemukan %d.', $totalAyahs));
        }

        $startJuz = [];

        foreach ($juzRefs as $juzRef) {
            $key = $juzRef['surah'] . ':' . $juzRef['ayah'];
            $idx = array_search($key, $ayahKeys, true);

            if ($idx === false) {
                throw new RuntimeException(sprintf('Awal juz %d (%s) tidak ditemukan dalam teks.', $juzRef['juz'], $key));
            }

            $startJuz[$idx] = $juzRef['juz'];
        }

        $currentJuz = 1;
        $flatIndex  = 0;

        foreach ($surahs as &$surah) {
            foreach ($surah['ayahs'] as &$ayah) {
                if (isset($startJuz[$flatIndex])) {
                    $currentJuz = $startJuz[$flatIndex];
                }

                $ayah['juz'] = $currentJuz;
                $flatIndex++;
            }
            unset($ayah);
        }
        unset($surah);

        $checksumPayload = array_map(static fn (array $surah): array => [
            'nomor'       => $surah['nomor'],
            'name'        => $surah['name'],
            'arabic_name' => $surah['arabic_name'],
            'translation' => $surah['translation'],
            'ayah_count'  => $surah['ayah_count'],
            'revelation'  => $surah['revelation'],
            'ayahs'       => array_map(static fn (array $ayah): array => [
                'ayah'        => $ayah['ayah'],
                'arabic'      => $ayah['arabic'],
                'translation' => $ayah['translation'],
                'latin'       => $ayah['latin'],
                'tafsir'      => $ayah['tafsir'],
                'juz'         => $ayah['juz'],
                'audio_url'   => $ayah['audio_url'],
            ], $surah['ayahs']),
        ], $surahs);

        $checksum    = $this->checksum($checksumPayload);
        $juzChecksum = $this->checksum($juzRefs);
        $now         = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $surahIds = [];

            foreach ($this->db->table('quran_surahs')->select('id, nomor')->get()->getResultArray() as $row) {
                $surahIds[(int) $row['nomor']] = (int) $row['id'];
            }

            $ayahIds = [];

            foreach ($this->db->table('quran_ayahs')->select('id, surah, ayah')->get()->getResultArray() as $row) {
                $ayahIds[$row['surah'] . ':' . $row['ayah']] = (int) $row['id'];
            }

            foreach ($surahs as $surah) {
                $surahPayload = [
                    'name'        => $surah['name'],
                    'arabic_name' => $surah['arabic_name'],
                    'translation' => $surah['translation'],
                    'ayah_count'  => $surah['ayah_count'],
                    'revelation'  => $surah['revelation'],
                    'updated_at'  => $now,
                ];

                if (isset($surahIds[$surah['nomor']])) {
                    $surahId = $surahIds[$surah['nomor']];
                    $this->db->table('quran_surahs')->where('id', $surahId)->update($surahPayload);
                } else {
                    $this->db->table('quran_surahs')->insert($surahPayload + [
                        'nomor'      => $surah['nomor'],
                        'created_at' => $now,
                    ]);
                    $surahId = (int) $this->db->insertID();
                    $surahIds[$surah['nomor']] = $surahId;
                }

                foreach ($surah['ayahs'] as $ayah) {
                    $ayahPayload = [
                        'text_arabic'      => $ayah['arabic'],
                        'text_translation' => $ayah['translation'],
                        'juz'              => $ayah['juz'],
                        'latin'            => $ayah['latin'],
                        'tafsir'           => $ayah['tafsir'],
                        'audio_url'        => $ayah['audio_url'],
                        'updated_at'       => $now,
                    ];
                    $key = $surah['nomor'] . ':' . $ayah['ayah'];

                    if (isset($ayahIds[$key])) {
                        $this->db->table('quran_ayahs')->where('id', $ayahIds[$key])->update($ayahPayload);
                    } else {
                        $this->db->table('quran_ayahs')->insert($ayahPayload + [
                            'surah_id'   => $surahId,
                            'surah'      => $surah['nomor'],
                            'ayah'       => $ayah['ayah'],
                            'page'       => null,
                            'tajwid'     => null,
                            'created_at' => $now,
                        ]);
                    }
                }
            }

            $published    = $this->publishOrFail('quran', $version, $checksum, $this->withSource($refs, 'equran.id (teks Kemenag RI)'));
            $juzPublished = $this->publishOrFail('quran_juz', $version, $juzChecksum, $this->withSource($refs, 'alquran.cloud (peta juz)'));

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return [
            'ok'           => true,
            'dataset'      => 'quran',
            'version'      => $version,
            'checksum'     => $checksum,
            'juz_checksum' => $juzChecksum,
            'surahs'       => 114,
            'ayahs'        => $totalAyahs,
            'juz'          => 30,
            'published'    => $published,
            'juz_published' => $juzPublished,
        ];
    }

    /**
     * Impor doa (EQuran.id) + Al-Ma'tsurat + tasbih (seed lokal terkurasi).
     *
     * @param array<string, mixed> $refs
     *
     * @return array<string, mixed>
     */
    public function importDhikr(array $refs, string $version = '1.0.0', bool $withDoa = true): array
    {
        $this->assertRefs($refs);

        $seedPath = ROOTPATH . 'resources/content/dhikr_seed.json';

        if (! is_file($seedPath)) {
            throw new RuntimeException('Berkas seed dzikir tidak ditemukan: resources/content/dhikr_seed.json');
        }

        $seedRaw = file_get_contents($seedPath);
        $seed    = is_string($seedRaw) ? json_decode($seedRaw, true) : null;

        if (! is_array($seed)) {
            throw new RuntimeException('Berkas seed dzikir bukan JSON yang valid.');
        }

        $items = [];

        foreach (['matsurat', 'tasbih'] as $type) {
            foreach ($seed[$type] ?? [] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $resolved = $this->resolveSeedItem($type, $item, (string) $refs['verified_by']);
                $items[]  = $resolved;
            }
        }

        if ($withDoa) {
            $doaResponse = $this->http->get(self::EQURAN_BASE . '/api/doa');
            $doaList     = $doaResponse['data'] ?? null;

            if (! is_array($doaList)) {
                throw new RuntimeException('Data doa dari EQuran.id tidak valid.');
            }

            foreach (array_values($doaList) as $index => $doa) {
                if (! is_array($doa)) {
                    continue;
                }

                $arabic = trim((string) ($doa['ar'] ?? ''));
                $title  = trim((string) ($doa['nama'] ?? ''));

                if ($arabic === '' || $title === '') {
                    continue;
                }

                $group = trim((string) ($doa['grup'] ?? 'doa'));

                $items[] = [
                    'type'        => 'doa',
                    'variant'     => mb_substr($group !== '' ? $group : 'doa', 0, 64),
                    'session'     => null,
                    'order'       => $index + 1,
                    'title'       => mb_substr($title, 0, 200),
                    'arabic'      => $arabic,
                    'translation' => trim((string) ($doa['idn'] ?? '')),
                    'source'      => mb_substr(sprintf('EQuran.id Doa #%d (%s)', (int) ($doa['id'] ?? $index + 1), $group), 0, 255),
                    'verified_by' => mb_substr((string) $refs['verified_by'], 0, 150),
                ];
            }
        }

        if ($items === []) {
            throw new RuntimeException('Tidak ada butir dzikir yang berhasil disiapkan.');
        }

        $checksumPayload = array_map(static fn (array $item): array => [
            'type'        => $item['type'],
            'variant'     => $item['variant'],
            'session'     => $item['session'],
            'order'       => $item['order'],
            'title'       => $item['title'],
            'arabic'      => $item['arabic'],
            'translation' => $item['translation'],
            'source'      => $item['source'],
            'verified_by' => $item['verified_by'],
        ], $items);

        $checksum = $this->checksum($checksumPayload);
        $now      = TimeService::toStorage(TimeService::now());

        $counts = ['doa' => 0, 'matsurat' => 0, 'tasbih' => 0];

        $this->db->transBegin();

        try {
            $this->db->query('DELETE FROM dhikr_items');

            foreach ($items as $item) {
                $this->db->table('dhikr_items')->insert([
                    'type'             => $item['type'],
                    'variant'          => $item['variant'],
                    'session'          => $item['session'],
                    'order'            => $item['order'],
                    'title'            => $item['title'],
                    'text_arabic'      => $item['arabic'],
                    'text_translation' => $item['translation'],
                    'hadith_source'    => $item['source'],
                    'verified_by'      => $item['verified_by'],
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ]);
                $counts[$item['type']]++;
            }

            $published = $this->publishOrFail('dhikr', $version, $checksum, $this->withSource($refs, 'equran.id + almatsurat.id'));

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return [
            'ok'        => true,
            'dataset'   => 'dhikr',
            'version'   => $version,
            'checksum'  => $checksum,
            'counts'    => $counts,
            'published' => $published,
        ];
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private function resolveSeedItem(string $type, array $item, string $verifiedBy): array
    {
        $arabic      = trim((string) ($item['arabic'] ?? ''));
        $translation = trim((string) ($item['translation'] ?? ''));

        if (isset($item['quran_refs']) && is_array($item['quran_refs'])) {
            $arabicParts = [];
            $transParts  = [];

            foreach ($item['quran_refs'] as $ref) {
                if (! is_array($ref) || count($ref) !== 2) {
                    throw new RuntimeException('quran_refs pada seed dzikir tidak valid.');
                }

                $ayah = $this->db->table('quran_ayahs')
                    ->where('surah', (int) $ref[0])
                    ->where('ayah', (int) $ref[1])
                    ->get()
                    ->getRowArray();

                if ($ayah === null) {
                    throw new RuntimeException(sprintf('Ayat %d:%d belum diimpor; jalankan impor quran lebih dulu.', (int) $ref[0], (int) $ref[1]));
                }

                $arabicParts[] = (string) $ayah['text_arabic'];
                $transParts[]  = (string) $ayah['text_translation'];
            }

            if ($arabic === '') {
                $arabic = implode("\n", $arabicParts);
            }

            if ($translation === '') {
                $translation = implode("\n", $transParts);
            }
        }

        if ($arabic === '' || $translation === '') {
            throw new RuntimeException(sprintf('Butir dzikir %s tidak memiliki teks lengkap.', (string) ($item['title'] ?? '?')));
        }

        return [
            'type'        => $type,
            'variant'     => isset($item['variant']) ? mb_substr(trim((string) $item['variant']), 0, 64) : null,
            'session'     => isset($item['session']) ? mb_substr(trim((string) $item['session']), 0, 32) : null,
            'order'       => (int) ($item['order'] ?? 0),
            'title'       => mb_substr(trim((string) ($item['title'] ?? '')), 0, 200),
            'arabic'      => $arabic,
            'translation' => $translation,
            'source'      => mb_substr(trim((string) ($item['source'] ?? '')), 0, 255),
            'verified_by' => mb_substr($verifiedBy, 0, 150),
        ];
    }

    /**
     * @param array<string, mixed> $refs
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function publishOrFail(string $dataset, string $version, string $checksum, array $refs): array
    {
        $result = $this->versions->publish($dataset, $version, $checksum, $refs);

        if (! ($result['ok'] ?? false)) {
            $fields = $result['fields'] ?? [];
            $first  = $fields === [] ? 'Gerbang rilis konten menolak publikasi.' : (string) reset($fields)[0];

            throw new RuntimeException($first);
        }

        return $result['data'];
    }

    /**
     * @param array<string, mixed> $refs
     *
     * @return array<string, mixed>
     */
    private function withSource(array $refs, string $source): array
    {
        $refs['source'] = $source;

        return $refs;
    }

    /**
     * @param array<string, mixed> $refs
     */
    private function assertRefs(array $refs): void
    {
        $errors = $this->versions->validateRefs($refs);

        if ($errors !== []) {
            throw new RuntimeException((string) reset($errors)[0]);
        }
    }

    /**
     * @param mixed $payload
     */
    private function checksum($payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (! is_string($json)) {
            throw new RuntimeException('Gagal menghitung checksum dataset.');
        }

        return hash('sha256', $json);
    }
}
