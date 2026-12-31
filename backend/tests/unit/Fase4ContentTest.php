<?php

namespace Tests\Unit;

use App\Libraries\JsonHttpClient;
use App\Libraries\PrayerTimezones;
use App\Libraries\TimeService;
use App\Services\BookmarkService;
use App\Services\CalendarService;
use App\Services\ContentImporter;
use App\Services\ContentVersionService;
use App\Services\DhikrService;
use App\Services\PrayerPreferenceService;
use App\Services\PrayerScheduleService;
use App\Services\QuranService;
use Tests\Support\Fase1TestCase;

/**
 * Fase 4 - Ibadah & PWA (sisi API): jadwal sholat, kalender Hijriah/puasa,
 * Al-Qur'an, dzikir, bookmark privat, preferensi kota, impor konten.
 *
 * Cakupan: FR-PRY-01..07, FR-QRN-01..06, FR-CNT-01, BR-12, SEC-02, UAT-01/02/08.
 *
 * @internal
 */
final class Fase4ContentTest extends Fase1TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function refs(): array
    {
        return [
            'source'      => 'equran.id',
            'license_ref' => 'Izin uji',
            'tashih_ref'  => 'Tashih uji',
            'verified_by' => 'Verifikator Uji',
        ];
    }

    private function fakeHttp(callable $handler): JsonHttpClient
    {
        return new class ($handler) extends JsonHttpClient {
            /** @var callable */
            public $handler;

            public function __construct(callable $handler)
            {
                parent::__construct(5);
                $this->handler = $handler;
            }

            public function get(string $url, array $query = []): array
            {
                return ($this->handler)($url, $query);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function makeCity(string $code, string $province, string $name, string $timezone): array
    {
        $now = TimeService::toStorage(TimeService::now());

        db_connect()->table('cities')->insert([
            'code'       => $code,
            'province'   => $province,
            'name'       => $name,
            'timezone'   => $timezone,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'id'         => (int) db_connect()->insertID(),
            'code'       => $code,
            'province'   => $province,
            'name'       => $name,
            'timezone'   => $timezone,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function makeSurah(int $nomor, int $ayahCount, string $name = ''): array
    {
        $now = TimeService::toStorage(TimeService::now());

        db_connect()->table('quran_surahs')->insert([
            'nomor'       => $nomor,
            'name'        => $name !== '' ? $name : 'Surah ' . $nomor,
            'arabic_name' => 'سورة ' . $nomor,
            'translation' => 'Terjemah ' . $nomor,
            'ayah_count'  => $ayahCount,
            'revelation'  => 'Makkiyah',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        $surahId = (int) db_connect()->insertID();

        for ($ayah = 1; $ayah <= $ayahCount; $ayah++) {
            db_connect()->table('quran_ayahs')->insert([
                'surah_id'         => $surahId,
                'surah'            => $nomor,
                'ayah'             => $ayah,
                'text_arabic'      => 'نص ' . $nomor . ':' . $ayah,
                'text_translation' => 'Terjemah ' . $nomor . ':' . $ayah,
                'juz'              => 1,
                'page'             => null,
                'tajwid'           => null,
                'latin'            => 'Latin ' . $nomor . ':' . $ayah,
                'tafsir'           => 'Tafsir ' . $nomor . ':' . $ayah,
                'audio_url'        => 'https://cdn.equran.id/audio/' . sprintf('%03d%03d', $nomor, $ayah) . '.mp3',
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
        }

        return [$surahId, $ayahCount];
    }

    private function publishDataset(string $dataset, string $version = '1.0.0'): void
    {
        $result = (new ContentVersionService())->publish(
            $dataset,
            $version,
            hash('sha256', $dataset . $version),
            $this->refs()
        );

        $this->assertTrue($result['ok'], 'publish ' . $dataset);
    }

    // -----------------------------------------------------------------------
    // FR-CNT-01: gerbang rilis konten
    // -----------------------------------------------------------------------

    public function testContentReleaseGateRequiresCompleteReferences(): void
    {
        $service = new ContentVersionService();
        $result  = $service->publish('quran', '1.0.0', hash('sha256', 'x'), []);

        $this->assertFalse($result['ok']);
        $this->assertSame('CONTENT_RELEASE_BLOCKED', $result['error']);
        $this->assertArrayHasKey('source', $result['fields']);
        $this->assertArrayHasKey('license_ref', $result['fields']);
        $this->assertArrayHasKey('tashih_ref', $result['fields']);
        $this->assertArrayHasKey('verified_by', $result['fields']);
        $this->assertNull($service->published('quran'));

        $badChecksum = $service->publish('quran', '1.0.0', 'abc', $this->refs());
        $this->assertFalse($badChecksum['ok']);

        $ok = $service->publish('quran', '1.0.0', hash('sha256', 'x'), $this->refs());
        $this->assertTrue($ok['ok']);
        $this->assertSame('Verifikator Uji', $ok['data']['verified_by']);
        $this->assertNotNull($ok['data']['published_at']);

        $map = $service->publishedMap();
        $this->assertArrayHasKey('quran', $map);
        $this->assertSame(hash('sha256', 'x'), $map['quran']['checksum']);
    }

    // -----------------------------------------------------------------------
    // FR-PRY-01..03: kota dan jadwal sholat
    // -----------------------------------------------------------------------

    public function testPrayerCitiesListFiltersByProvince(): void
    {
        $this->makeCity('c-tegal', 'Jawa Tengah', 'Kota Tegal', 'Asia/Jakarta');
        $this->makeCity('c-makassar', 'Sulawesi Selatan', 'Kota Makassar', 'Asia/Makassar');

        $service = new PrayerScheduleService();
        $all     = $service->cities([]);

        $this->assertTrue($all['ok']);
        $this->assertSame(2, $all['meta']['total']);
        $this->assertContains('Jawa Tengah', $all['meta']['provinces']);
        $this->assertSame('WIB', $all['data'][0]['zone'] === 'WITA' ? 'WIB' : $all['data'][0]['zone']);

        $filtered = $service->cities(['province' => 'Sulawesi Selatan']);
        $this->assertSame(1, $filtered['meta']['total']);
        $this->assertSame('Kota Makassar', $filtered['data'][0]['name']);
        $this->assertSame('WITA', $filtered['data'][0]['zone']);
    }

    public function testPrayerScheduleIsCachedAndFallsBackToSavedSchedule(): void
    {
        $city = $this->makeCity('c-tegal', 'Jawa Tengah', 'Kota Tegal', 'Asia/Jakarta');

        $calls = 0;
        $provider = $this->fakeHttp(function (string $url, array $query) use (&$calls): array {
            $calls++;
            $this->assertStringContainsString('/api/v2/shalat', $url);

            $days = [];

            for ($d = 1; $d <= 31; $d++) {
                $days[] = [
                    'tanggal'         => $d,
                    'tanggal_lengkap' => sprintf('2026-12-%02d', $d),
                    'imsak'           => '03:56',
                    'subuh'           => '04:06',
                    'terbit'          => '05:20',
                    'dzuhur'          => '11:45',
                    'ashar'           => '15:10',
                    'maghrib'         => '18:04',
                    'isya'            => '19:14',
                ];
            }

            return ['code' => 200, 'data' => ['jadwal' => $days]];
        });

        $service = new PrayerScheduleService(null, $provider);
        $fresh   = $service->schedule(['city' => 'c-tegal', 'month' => '2026-12']);
        $this->assertTrue($fresh['ok']);
        $this->assertSame(31, count($fresh['data']['days']));
        $this->assertSame('provider', $fresh['meta']['source']);
        $this->assertFalse($fresh['meta']['stale']);
        $this->assertSame('04:06', $fresh['data']['days'][0]['fajr']);
        $this->assertSame('Asia/Jakarta', $fresh['data']['city']['timezone']);
        $this->assertSame(1, $calls);
        $this->assertSame(31, db_connect()->table('prayer_schedules_cache')->where('city_id', $city['id'])->countAllResults());

        // Cache segar dipakai ulang tanpa memanggil penyedia.
        $cached = $service->schedule(['city' => 'c-tegal', 'month' => '2026-12']);
        $this->assertSame('cache', $cached['meta']['source']);
        $this->assertSame(1, $calls);

        // Cache kedaluwarsa + penyedia gagal -> tampilkan jadwal tersimpan.
        db_connect()->table('prayer_schedules_cache')
            ->where('city_id', $city['id'])
            ->update(['fetched_at' => '2020-01-01 00:00:00']);

        $failing = new PrayerScheduleService(null, $this->fakeHttp(function (): array {
            throw new \RuntimeException('offline');
        }));
        $stale = $failing->schedule(['city' => 'c-tegal', 'month' => '2026-12']);
        $this->assertTrue($stale['ok']);
        $this->assertTrue($stale['meta']['stale']);
        $this->assertSame('cache', $stale['meta']['source']);
        $this->assertSame(PrayerScheduleService::NOTICE_CACHED, $stale['meta']['notice']);

        // Tanpa cache sama sekali -> 502 yang jelas.
        $missing = $failing->schedule(['city' => 'c-tegal', 'month' => '2027-01']);
        $this->assertFalse($missing['ok']);
        $this->assertSame(502, $missing['status']);
        $this->assertSame('PRAYER_PROVIDER_UNAVAILABLE', $missing['error']);
    }

    public function testPrayerScheduleValidationAndUnknownCity(): void
    {
        $this->makeCity('c-tegal', 'Jawa Tengah', 'Kota Tegal', 'Asia/Jakarta');
        $service = new PrayerScheduleService(null, $this->fakeHttp(fn (): array => []));

        $missingCity = $service->schedule([]);
        $this->assertFalse($missingCity['ok']);
        $this->assertSame(422, $missingCity['status']);
        $this->assertArrayHasKey('city', $missingCity['fields']);

        $unknown = $service->schedule(['city' => 'tidak-ada']);
        $this->assertSame(404, $unknown['status']);
        $this->assertSame('CITY_NOT_FOUND', $unknown['error']);

        $badMonth = $service->schedule(['city' => 'c-tegal', 'month' => '2026-13']);
        $this->assertSame(422, $badMonth['status']);
        $this->assertArrayHasKey('month', $badMonth['fields']);
    }

    public function testTimezoneMappingCoversThreeZones(): void
    {
        $this->assertSame('Asia/Jakarta', PrayerTimezones::forProvince('Jawa Tengah'));
        $this->assertSame('Asia/Makassar', PrayerTimezones::forProvince('Sulawesi Selatan'));
        $this->assertSame('Asia/Jayapura', PrayerTimezones::forProvince('Papua'));
        $this->assertSame('WIB', PrayerTimezones::zoneLabel('Asia/Jakarta'));
        $this->assertSame('WITA', PrayerTimezones::zoneLabel('Asia/Makassar'));
        $this->assertSame('WIT', PrayerTimezones::zoneLabel('Asia/Jayapura'));
    }

    // -----------------------------------------------------------------------
    // FR-PRY-05..07: Hijriah dan puasa sunnah (BR-12)
    // -----------------------------------------------------------------------

    public function testHijriDateFollowsOffsetSetting(): void
    {
        $service = new CalendarService();

        $base = $service->toHijri('2000-01-01', 0);
        $this->assertSame(1420, $base['year']);
        $this->assertSame(9, $base['month']);
        $this->assertSame(24, $base['day']);
        $this->assertSame('Ramadhan', $base['month_name']);

        $now = TimeService::toStorage(TimeService::now());
        db_connect()->table('app_settings')->insert([
            'key' => 'hijri_offset', 'value' => '1', 'effective_from' => '2026-01-01',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->assertSame(1, $service->offsetFor('2026-12-31'));
        $this->assertSame(0, $service->offsetFor('2025-12-31'));

        $result = $service->hijri(['date' => '2026-12-31']);
        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['data']['offset']);
        $plain   = $service->toHijri('2026-12-31', 0);
        $shifted = $service->toHijri('2026-12-31', 1);
        $this->assertSame($shifted['formatted'], $result['data']['hijri']['formatted']);
        $this->assertNotSame($plain['formatted'], $result['data']['hijri']['formatted']);

        $invalid = $service->hijri(['date' => '2026-02-30']);
        $this->assertFalse($invalid['ok']);
        $this->assertSame(422, $invalid['status']);
    }

    public function testFastingRulesAndExclusions(): void
    {
        TimeService::freeze('2026-06-01 05:00:00');
        $service = new CalendarService();

        // Cari tanggal 13 Hijriah di bulan selain Ramadhan/Dzulhijjah.
        $ayyamulCount = 0;
        $mondayFound  = false;

        for ($date = '2026-01-01'; $date <= '2027-12-31'; $date = TimeService::addDays($date, 1)) {
            $hijri = $service->toHijri($date, 0);
            $day   = $service->fastingOn($date, 0);

            if ($hijri['month'] === 12 && $hijri['day'] === 13) {
                $this->assertTrue($day['is_excluded']);
                $this->assertFalse($day['is_fasting_day']);
                $this->assertContains('hari_haram_puasa', $day['exclusion_reasons']);
            }

            if ($hijri['month'] === 12 && $hijri['day'] === 14) {
                $this->assertFalse($day['is_excluded']);
                $this->assertContains('ayyamul_bidh', $day['reasons']);
            }

            if ($hijri['month'] === 9 && $hijri['day'] === 1) {
                $this->assertTrue($day['is_excluded']);
                $this->assertContains('ramadhan', $day['exclusion_reasons']);
                $this->assertFalse($day['is_fasting_day']);
            }

            if ($hijri['month'] === 10 && $hijri['day'] === 1) {
                $this->assertTrue($day['is_excluded']);
                $this->assertContains('idul_fitri', $day['exclusion_reasons']);
            }

            if ($day['weekday'] === 1 && ! $day['is_excluded'] && $day['is_fasting_day']) {
                $this->assertContains('senin_kamis', $day['reasons']);
                $mondayFound = true;
            }

            if ($hijri['month'] === 3 && $hijri['day'] === 13) {
                $this->assertContains('ayyamul_bidh', $day['reasons']);
                $ayyamulCount++;
            }
        }

        $this->assertGreaterThanOrEqual(1, $ayyamulCount);
        $this->assertTrue($mondayFound);

        // Pengingat malam H-1: besok hari puasa yang sah.
        $hijri = $service->toHijri('2027-01-04', 0);
        $this->assertNotEmpty($hijri);

        $found = null;

        for ($date = '2026-06-01'; $date <= '2026-12-31'; $date = TimeService::addDays($date, 1)) {
            $tomorrow = $service->fastingOn(TimeService::addDays($date, 1), 0);

            if ($tomorrow['is_fasting_day']) {
                $found = $date;
                break;
            }
        }

        $this->assertNotNull($found);
        $fasting = $service->fasting(['date' => $found]);
        $this->assertTrue($fasting['ok']);
        $this->assertTrue($fasting['data']['reminder_tonight']['show']);
        $this->assertNotEmpty($fasting['data']['reminder_tonight']['reasons']);

        // Malam sebelum hari terlarang tidak menampilkan pengingat.
        $beforeRamadhan = null;

        for ($date = '2026-01-01'; $date <= '2027-12-31'; $date = TimeService::addDays($date, 1)) {
            if ($service->fastingOn(TimeService::addDays($date, 1), 0)['exclusion_reasons'] === ['ramadhan']) {
                $beforeRamadhan = $date;
                break;
            }
        }

        $this->assertNotNull($beforeRamadhan);
        $noReminder = $service->fasting(['date' => $beforeRamadhan]);
        $this->assertFalse($noReminder['data']['reminder_tonight']['show']);
        $this->assertNull($noReminder['data']['reminder_tonight']['message']);
    }

    // -----------------------------------------------------------------------
    // FR-QRN-01/02/09: Al-Qur'an
    // -----------------------------------------------------------------------

    public function testQuranSurahsAndJuzNavigation(): void
    {
        $this->makeSurah(1, 7, 'Al-Fatihah');
        $this->makeSurah(2, 3, 'Al-Baqarah');
        db_connect()->table('quran_ayahs')->where('surah', 2)->update(['juz' => 2]);
        $this->publishDataset('quran', '2026.1');
        $this->publishDataset('quran_juz', '2026.1');

        $service = new QuranService();
        $list    = $service->surahs();
        $this->assertSame(2, $list['meta']['total']);
        $this->assertSame('equran.id', $list['meta']['source']);
        $this->assertSame('2026.1', $list['meta']['version']);
        $this->assertSame('Al-Fatihah', $list['data'][0]['name']);

        $surah = $service->surah('1');
        $this->assertTrue($surah['ok']);
        $this->assertCount(7, $surah['data']['ayahs']);
        $this->assertSame('نص 1:1', $surah['data']['ayahs'][0]['arabic']);
        $this->assertSame('Terjemah 1:1', $surah['data']['ayahs'][0]['translation']);
        $this->assertSame('Latin 1:1', $surah['data']['ayahs'][0]['latin']);
        $this->assertSame('Tafsir 1:1', $surah['data']['ayahs'][0]['tafsir']);
        $this->assertStringContainsString('cdn.equran.id', $surah['data']['ayahs'][0]['audio_url']);

        $this->assertSame(404, $service->surah('115')['status']);
        $this->assertSame(404, $service->surah('abc')['status']);

        $juz = $service->juz('1');
        $this->assertTrue($juz['ok']);
        $this->assertCount(7, $juz['data']['ayahs']);
        $this->assertSame(1, $juz['data']['juz']);
        $this->assertSame('equran.id', $juz['meta']['source']);
        $this->assertSame('alquran.cloud', $juz['meta']['juz_source']);

        $juz2 = $service->juz('2');
        $this->assertTrue($juz2['ok']);
        $this->assertCount(3, $juz2['data']['ayahs']);
        $this->assertSame(2, $juz2['data']['ayahs'][0]['surah']);

        $this->assertSame(422, $service->juz('31')['status']);
        $this->assertSame(404, $service->juz('3')['status']);
    }

    // -----------------------------------------------------------------------
    // FR-QRN-03/04: dzikir, doa, tasbih
    // -----------------------------------------------------------------------

    public function testDhikrListFiltersAndValidates(): void
    {
        $now = TimeService::toStorage(TimeService::now());

        foreach ([
            ['matsurat', 'sughro', 'pagi', 2, 'An-Nas'],
            ['matsurat', 'sughro', 'pagi', 1, 'Ayat Kursi'],
            ['matsurat', 'kubro', 'pagi', 1, 'Al-Baqarah 285'],
            ['tasbih', 'setelah-shalat', null, 1, 'Subhanallah'],
            ['doa', 'tidur', null, 1, 'Doa Sebelum Tidur'],
        ] as [$type, $variant, $session, $order, $title]) {
            db_connect()->table('dhikr_items')->insert([
                'type'             => $type,
                'variant'          => $variant,
                'session'          => $session,
                'order'            => $order,
                'title'            => $title,
                'text_arabic'      => 'نص',
                'text_translation' => 'Terjemah',
                'hadith_source'    => 'HR. Bukhari no. 1',
                'verified_by'      => 'Verifikator Uji',
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
        }

        $this->publishDataset('dhikr', '2026.2');

        $service = new DhikrService();
        $result  = $service->list(['type' => 'matsurat', 'variant' => 'sughro', 'session' => 'pagi']);
        $this->assertTrue($result['ok']);
        $this->assertCount(2, $result['data']);
        $this->assertSame('Ayat Kursi', $result['data'][0]['title']);
        $this->assertSame('An-Nas', $result['data'][1]['title']);
        $this->assertSame('HR. Bukhari no. 1', $result['data'][0]['source']);
        $this->assertSame('Verifikator Uji', $result['data'][0]['verified_by']);
        $this->assertSame('2026.2', $result['meta']['version']);

        $invalid = $service->list(['type' => 'lain']);
        $this->assertFalse($invalid['ok']);
        $this->assertSame(422, $invalid['status']);
    }

    // -----------------------------------------------------------------------
    // FR-QRN-06: bookmark privat dan terakhir dibaca
    // -----------------------------------------------------------------------

    public function testBookmarksArePrivateAndLastReadIsSingle(): void
    {
        $this->makeSurah(1, 7, 'Al-Fatihah');
        $a = $this->makeUser('peserta_a');
        $b = $this->makeUser('peserta_b');
        $service = new BookmarkService();

        $created = $service->store($a, ['surah' => 1, 'ayah' => 2, 'note' => 'Catatan A']);
        $this->assertTrue($created['ok']);
        $this->assertSame(201, $created['status']);
        $bookmarkId = $created['data']['id'];

        $replay = $service->store($a, ['surah' => 1, 'ayah' => 2, 'note' => 'Catatan baru']);
        $this->assertTrue($replay['ok']);
        $this->assertSame(200, $replay['status']);
        $this->assertTrue($replay['meta']['replayed']);
        $this->assertSame($bookmarkId, $replay['data']['id']);
        $this->assertSame(1, db_connect()->table('user_bookmarks')->where('user_id', $a['id'])->countAllResults());

        $listA = $service->list($a);
        $this->assertSame(1, $listA['meta']['total']);
        $this->assertSame('Al-Fatihah', $listA['data']['bookmarks'][0]['surah_name']);
        $this->assertSame('Catatan baru', $listA['data']['bookmarks'][0]['note']);
        $this->assertNull($listA['data']['last_read']);

        $listB = $service->list($b);
        $this->assertSame(0, $listB['meta']['total']);

        // Pengguna lain tidak dapat menghapus bookmark A: 404.
        $forbidden = $service->destroy($b, $bookmarkId);
        $this->assertFalse($forbidden['ok']);
        $this->assertSame(404, $forbidden['status']);
        $this->assertSame(1, db_connect()->table('user_bookmarks')->where('id', $bookmarkId)->countAllResults());

        $deleted = $service->destroy($a, $bookmarkId);
        $this->assertTrue($deleted['ok']);
        $this->assertSame(0, db_connect()->table('user_bookmarks')->where('id', $bookmarkId)->countAllResults());

        // last_read selalu satu baris per pengguna.
        $this->assertTrue($service->lastRead($a, ['surah' => 1, 'ayah' => 1])['ok']);
        $second = $service->lastRead($a, ['surah' => 1, 'ayah' => 3]);
        $this->assertTrue($second['ok']);
        $this->assertSame(1, db_connect()->table('user_bookmarks')->where('user_id', $a['id'])->where('type', 'last_read')->countAllResults());
        $this->assertSame(3, $second['data']['ayah']);

        $after = $service->list($a);
        $this->assertSame(3, $after['data']['last_read']['ayah']);

        $unknownAyah = $service->store($a, ['surah' => 1, 'ayah' => 99]);
        $this->assertSame(404, $unknownAyah['status']);
        $unknownField = $service->store($a, ['surah' => 1, 'ayah' => 1, 'extra' => true]);
        $this->assertSame(422, $unknownField['status']);
        $this->assertArrayHasKey('extra', $unknownField['fields']);
    }

    // -----------------------------------------------------------------------
    // FR-PRY-02: preferensi kota pengguna
    // -----------------------------------------------------------------------

    public function testPrayerPreferenceUpsert(): void
    {
        $user = $this->makeUser('peserta');
        $this->makeCity('c-tegal', 'Jawa Tengah', 'Kota Tegal', 'Asia/Jakarta');
        $this->makeCity('c-makassar', 'Sulawesi Selatan', 'Kota Makassar', 'Asia/Makassar');
        $service = new PrayerPreferenceService();

        $first = $service->set($user, ['city' => 'c-tegal']);
        $this->assertTrue($first['ok']);
        $this->assertSame('Kota Tegal', $first['data']['city']['name']);

        $second = $service->set($user, ['city' => 'c-makassar']);
        $this->assertTrue($second['ok']);
        $this->assertSame(1, db_connect()->table('prayer_preferences')->where('user_id', $user['id'])->countAllResults());
        $this->assertSame('Makassar', $service->get((int) $user['id'])['name'] === 'Kota Makassar' ? 'Makassar' : '?');
        $this->assertSame('Asia/Makassar', $service->get((int) $user['id'])['timezone']);

        $invalid = $service->set($user, ['city' => 'tidak-ada']);
        $this->assertFalse($invalid['ok']);
        $this->assertSame(422, $invalid['status']);

        $unknownField = $service->set($user, ['city' => 'c-tegal', 'x' => 1]);
        $this->assertArrayHasKey('x', $unknownField['fields']);
    }

    // -----------------------------------------------------------------------
    // Impor konten (FR-QRN-01..04, FR-CNT-01)
    // -----------------------------------------------------------------------

    public function testImportCitiesMapsTimezonesAndPublishesVersion(): void
    {
        $http = $this->fakeHttp(function (string $url, array $query): array {
            if (str_ends_with($url, '/provinsi')) {
                return ['data' => ['Jawa Tengah', 'Sulawesi Selatan', 'Papua']];
            }

            if (str_ends_with($url, '/kabkota')) {
                return match ($query['provinsi'] ?? '') {
                    'Jawa Tengah'      => ['data' => ['Kota Tegal', 'Kab. Brebes']],
                    'Sulawesi Selatan' => ['data' => ['Kota Makassar']],
                    default            => ['data' => ['Kota Jayapura']],
                };
            }

            return [];
        });

        $importer = new ContentImporter(null, $http);
        $result   = $importer->importCities($this->refs(), '2026.12.1');

        $this->assertTrue($result['ok']);
        $this->assertSame(4, $result['count']);
        $this->assertStringMatchesFormat('%x', $result['checksum']);

        $rows = db_connect()->table('cities')->orderBy('name', 'ASC')->get()->getResultArray();
        $byName = [];

        foreach ($rows as $row) {
            $byName[$row['name']] = $row;
        }

        $this->assertSame('Asia/Jakarta', $byName['Kota Tegal']['timezone']);
        $this->assertSame('Asia/Makassar', $byName['Kota Makassar']['timezone']);
        $this->assertSame('Asia/Jayapura', $byName['Kota Jayapura']['timezone']);

        $version = (new ContentVersionService())->published('cities');
        $this->assertNotNull($version);
        $this->assertSame('2026.12.1', $version['version']);
        $this->assertSame($result['checksum'], $version['checksum']);
        $this->assertStringContainsString('equran.id', (string) $version['source']);

        // Impor ulang idempoten.
        $again = $importer->importCities($this->refs(), '2026.12.1');
        $this->assertSame(4, $again['count']);
        $this->assertSame(4, db_connect()->table('cities')->countAllResults());

        // Gerbang rilis menolak sebelum menyentuh penyedia.
        $called = false;
        $strict = $this->fakeHttp(function () use (&$called): array {
            $called = true;

            return [];
        });

        try {
            (new ContentImporter(null, $strict))->importCities([], 'x');
            $this->fail('Seharusnya ditolak gerbang rilis.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('wajib', strtolower($e->getMessage()));
        }

        $this->assertFalse($called);
    }

    public function testImportQuranEnforces114And6236AndRecordsJuz(): void
    {
        // Distribusi uji: surah 1-113 masing-masing 55 ayat, surah 114 = 21 ayat.
        $counts = [];
        $total  = 0;

        for ($n = 1; $n <= 114; $n++) {
            $counts[$n] = $n === 114 ? 21 : 55;
            $total += $counts[$n];
        }

        $this->assertSame(6236, $total);

        $ayahKeys = [];

        foreach ($counts as $surah => $count) {
            for ($ayah = 1; $ayah <= $count; $ayah++) {
                $ayahKeys[] = $surah . ':' . $ayah;
            }
        }

        $juzRefs = [];

        for ($juz = 1; $juz <= 30; $juz++) {
            $index = intdiv(($juz - 1) * 6236, 30);
            [$surah, $ayah] = array_map('intval', explode(':', $ayahKeys[$index]));
            $juzRefs[] = ['surah' => $surah, 'ayah' => $ayah];
        }

        $listPayload = [];

        foreach ($counts as $nomor => $count) {
            $listPayload[] = [
                'nomor'      => $nomor,
                'nama'       => 'سورة ' . $nomor,
                'namaLatin'  => 'Surah ' . $nomor,
                'jumlahAyat' => $count,
                'tempatTurun' => 'Mekah',
                'arti'       => 'Arti ' . $nomor,
            ];
        }

        $http = $this->fakeHttp(function (string $url, array $query) use ($counts, $listPayload, $juzRefs): array {
            if (str_contains($url, 'api.alquran.cloud/v1/meta')) {
                return ['data' => ['juzs' => ['references' => $juzRefs]]];
            }

            if (str_ends_with($url, '/api/v2/surat')) {
                return ['data' => $listPayload];
            }

            if (preg_match('#/api/v2/surat/(\d+)$#', $url, $m) === 1) {
                $nomor = (int) $m[1];
                $ayat  = [];

                for ($a = 1; $a <= $counts[$nomor]; $a++) {
                    $ayat[] = [
                        'nomorAyat'    => $a,
                        'teksArab'     => 'نص ' . $nomor . ':' . $a,
                        'teksLatin'    => 'Latin ' . $nomor . ':' . $a,
                        'teksIndonesia' => 'Terjemah ' . $nomor . ':' . $a,
                        'audio'        => ['05' => 'https://cdn.equran.id/audio/005' . sprintf('%03d%03d', $nomor, $a) . '.mp3'],
                    ];
                }

                return ['data' => ['nomor' => $nomor, 'ayat' => $ayat]];
            }

            if (preg_match('#/api/v2/tafsir/(\d+)$#', $url, $m) === 1) {
                $nomor = (int) $m[1];
                $rows  = [];

                for ($a = 1; $a <= $counts[$nomor]; $a++) {
                    $rows[] = ['ayat' => $a, 'teks' => 'Tafsir ' . $nomor . ':' . $a];
                }

                return ['data' => ['tafsir' => $rows]];
            }

            return [];
        });

        $importer = new ContentImporter(null, $http);
        $result   = $importer->importQuran($this->refs(), '2026.12.1', true);

        $this->assertTrue($result['ok']);
        $this->assertSame(114, $result['surahs']);
        $this->assertSame(6236, $result['ayahs']);
        $this->assertSame(30, $result['juz']);
        $this->assertSame(114, db_connect()->table('quran_surahs')->countAllResults());
        $this->assertSame(6236, db_connect()->table('quran_ayahs')->countAllResults());

        $first = db_connect()->table('quran_ayahs')->where('surah', 1)->where('ayah', 1)->get()->getRowArray();
        $last  = db_connect()->table('quran_ayahs')->where('surah', 114)->where('ayah', 21)->get()->getRowArray();
        $this->assertSame(1, (int) $first['juz']);
        $this->assertSame(30, (int) $last['juz']);
        $this->assertSame('Tafsir 1:1', $first['tafsir']);
        $this->assertSame('Latin 1:1', $first['latin']);
        $this->assertStringContainsString('cdn.equran.id', (string) $first['audio_url']);

        $juzStart = $juzRefs[1];
        $startRow = db_connect()->table('quran_ayahs')
            ->where('surah', $juzStart['surah'])
            ->where('ayah', $juzStart['ayah'])
            ->get()
            ->getRowArray();
        $this->assertSame(2, (int) $startRow['juz']);

        $version = (new ContentVersionService())->published('quran');
        $this->assertNotNull($version);
        $this->assertSame($result['checksum'], $version['checksum']);
        $this->assertStringContainsString('equran.id', (string) $version['source']);

        $juzVersion = (new ContentVersionService())->published('quran_juz');
        $this->assertNotNull($juzVersion);
        $this->assertSame($result['juz_checksum'], $juzVersion['checksum']);
        $this->assertStringContainsString('alquran.cloud', (string) $juzVersion['source']);

        $quran = new QuranService();
        $this->assertSame(114, $quran->surahs()['meta']['total']);
        $juz = $quran->juz('2');
        $this->assertTrue($juz['ok']);
        $this->assertSame($juzStart['surah'], $juz['meta']['start']['surah']);
        $this->assertSame($juzStart['ayah'], $juz['meta']['start']['ayah']);

        // Impor ulang tidak menggandakan baris.
        $again = $importer->importQuran($this->refs(), '2026.12.1', true);
        $this->assertTrue($again['ok']);
        $this->assertSame(6236, db_connect()->table('quran_ayahs')->countAllResults());
    }

    public function testImportQuranRejectsIncompleteDataset(): void
    {
        $http = $this->fakeHttp(function (string $url): array {
            if (str_contains($url, 'api.alquran.cloud/v1/meta')) {
                $refs = [];

                for ($juz = 1; $juz <= 30; $juz++) {
                    $refs[] = ['surah' => 1, 'ayah' => 1];
                }

                return ['data' => ['juzs' => ['references' => $refs]]];
            }

            return ['data' => [['nomor' => 1, 'namaLatin' => 'Al-Fatihah', 'jumlahAyat' => 7]]];
        });

        try {
            (new ContentImporter(null, $http))->importQuran($this->refs(), 'x', false);
            $this->fail('Dataset tidak lengkap seharusnya ditolak.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('114', $e->getMessage());
        }

        $this->assertNull((new ContentVersionService())->published('quran'));
        $this->assertSame(0, db_connect()->table('quran_surahs')->countAllResults());
    }

    public function testImportDhikrFromSeedAndEquranDoa(): void
    {
        $this->makeSurah(2, 286, 'Al-Baqarah');
        $this->makeSurah(112, 4, 'Al-Ikhlas');
        $this->makeSurah(113, 5, 'Al-Falaq');
        $this->makeSurah(114, 6, 'An-Nas');

        $http = $this->fakeHttp(function (string $url): array {
            if (str_ends_with($url, '/api/doa')) {
                return ['data' => [
                    ['id' => 1, 'grup' => 'Tidur', 'nama' => 'Doa Sebelum Tidur', 'ar' => 'بِسْمِكَ اللَّهُمَّ', 'idn' => 'Dengan nama-Mu ya Allah.'],
                    ['id' => 2, 'grup' => 'Tidur', 'nama' => 'Doa Bangun Tidur', 'ar' => 'الْحَمْدُ لِلَّهِ', 'idn' => 'Segala puji bagi Allah.'],
                ]];
            }

            return [];
        });

        $importer = new ContentImporter(null, $http);
        $result   = $importer->importDhikr($this->refs(), '2026.12.1', true);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['counts']['doa']);
        $this->assertSame(28, $result['counts']['matsurat']);
        $this->assertSame(5, $result['counts']['tasbih']);

        $dhikr = new DhikrService();
        $sughroPagi = $dhikr->list(['type' => 'matsurat', 'variant' => 'sughro', 'session' => 'pagi']);
        $this->assertCount(6, $sughroPagi['data']);
        $this->assertSame('Ayat Kursi', $sughroPagi['data'][1]['title']);
        $this->assertStringContainsString('Al-Baqarah', (string) $sughroPagi['data'][1]['source']);
        $this->assertNotEmpty($sughroPagi['data'][1]['arabic']);
        $this->assertSame('Verifikator Uji', $sughroPagi['data'][1]['verified_by']);

        $kubroPagi = $dhikr->list(['type' => 'matsurat', 'variant' => 'kubro', 'session' => 'pagi']);
        $this->assertCount(8, $kubroPagi['data']);
        $this->assertSame('Al-Baqarah 286', $kubroPagi['data'][7]['title']);

        $doa = $dhikr->list(['type' => 'doa']);
        $this->assertCount(2, $doa['data']);
        $this->assertSame('Doa Sebelum Tidur', $doa['data'][0]['title']);
        $this->assertStringContainsString('EQuran.id Doa #1', (string) $doa['data'][0]['source']);

        $tasbih = $dhikr->list(['type' => 'tasbih']);
        $this->assertCount(5, $tasbih['data']);
        $this->assertNotEmpty($tasbih['data'][0]['source']);

        $version = (new ContentVersionService())->published('dhikr');
        $this->assertNotNull($version);
        $this->assertSame($result['checksum'], $version['checksum']);

        // Tanpa refs: ditolak sebelum memanggil penyedia.
        try {
            (new ContentImporter(null, $this->fakeHttp(fn (): array => [])))->importDhikr([], 'x', true);
            $this->fail('Seharusnya ditolak gerbang rilis.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('wajib', strtolower($e->getMessage()));
        }
    }
}
