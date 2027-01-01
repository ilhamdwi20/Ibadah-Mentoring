<?php

namespace Tests\Unit;

use App\Libraries\TimeService;
use App\Services\ConsentService;
use App\Services\YaumiyahHalanganService;
use App\Services\YaumiyahLogService;
use App\Services\YaumiyahReportExportService;
use App\Services\YaumiyahReportService;
use App\Services\YaumiyahSummaryService;
use App\Services\YaumiyahTargetService;
use Tests\Support\Fase1TestCase;

/**
 * Fase 3 - yaumiyah: target, log harian, tilawah, halangan, ringkasan,
 * laporan pembina, snapshot, ekspor.
 *
 * Cakupan: FR-YMY-01..09, FR-RPT-01/02/03/06, BR-04, BR-05, BR-06, BR-11,
 * BR-16, BR-18, BR-19, BR-20, BR-21; UAT-06, 07, 10, 12, 13, 16, 22.
 *
 * @internal
 */
final class YaumiyahTest extends Fase1TestCase
{
    private function setSetting(string $key, ?string $value, string $effectiveFrom = '2027-01-01'): void
    {
        $now = TimeService::toStorage(TimeService::now());

        db_connect()->table('app_settings')->insert([
            'key'            => $key,
            'value'          => $value,
            'effective_from' => $effectiveFrom,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function makeParticipant(int $groupId, string $username, string $joinedDate, string $gender = 'L', string $name = ''): array
    {
        $user = $this->makeUser($username, 'user', [
            'gender' => $gender,
            'name'   => $name !== '' ? $name : ucfirst($username),
        ]);

        $this->addMembership((int) $user['id'], $groupId, $joinedDate);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function ensureCycle(int $groupId, string $date): array
    {
        return (new \App\Libraries\CycleService())->ensureCycleForDate($groupId, $date);
    }

    private function setTargetDirect(int $userId, string $component, int $value, string $effectiveCycleStart): void
    {
        $now = TimeService::toStorage(TimeService::now());

        db_connect()->table('yaumiyah_targets')->insert([
            'user_id'               => $userId,
            'component'             => $component,
            'value'                 => $value,
            'effective_cycle_start' => $effectiveCycleStart,
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);
    }

    // -----------------------------------------------------------------------
    // FR-YMY-04/08, BR-05, BR-16: target berversi per siklus
    // -----------------------------------------------------------------------

    public function testTargetsAreVersionedPerCycleAndOldReportsStayUnchanged(): void
    {
        TimeService::freeze('2027-01-06 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $user    = $this->makeParticipant($groupId, 'budi', '2027-01-01');
        $cycle   = $this->ensureCycle($groupId, '2027-01-06');

        $service = new YaumiyahTargetService();
        $initial = $service->get($user);
        $this->assertTrue($initial['ok']);
        $this->assertSame(5, $initial['data']['targets']['jamaah']);
        $this->assertSame(0, $initial['data']['targets']['qiyam']);

        // Target pertama berlaku pada siklus berjalan.
        $first = $service->update($user, ['qiyam' => 3]);
        $this->assertTrue($first['ok']);
        $this->assertSame(3, $first['data']['targets']['qiyam']);
        $this->assertSame((string) $cycle['start_date'], $first['data']['applied']['qiyam']['effective_cycle_start']);

        $calc = new \App\Services\YaumiyahCalculator();
        $this->assertSame(3, $calc->targetForCycle((int) $user['id'], 'qiyam', (string) $cycle['start_date']));

        // Perubahan berikutnya berlaku mulai siklus berikutnya (19 Jan),
        // siklus berjalan 12-18 Jan tetap memakai target lama.
        TimeService::freeze('2027-01-12 03:00:00');
        $nextCycle = $this->ensureCycle($groupId, '2027-01-12');
        $this->assertSame('2027-01-12', (string) $nextCycle['start_date']);

        $second = $service->update($user, ['qiyam' => 7]);
        $this->assertTrue($second['ok']);
        $this->assertSame('2027-01-19', $second['data']['applied']['qiyam']['effective_cycle_start']);
        $this->assertSame('2027-01-19', $second['data']['next_cycle_start']);

        // Siklus lama tetap memakai target lama (FR-YMY-08); siklus 19 Jan
        // memakai target baru.
        $this->assertSame(3, $calc->targetForCycle((int) $user['id'], 'qiyam', (string) $cycle['start_date']));
        $this->assertSame(3, $calc->targetForCycle((int) $user['id'], 'qiyam', (string) $nextCycle['start_date']));
        $this->assertSame(7, $calc->targetForCycle((int) $user['id'], 'qiyam', '2027-01-19'));
    }

    public function testInvalidTargetsAreRejected(): void
    {
        TimeService::freeze('2027-01-06 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $user    = $this->makeParticipant($groupId, 'budi', '2027-01-01');
        $this->ensureCycle($groupId, '2027-01-06');

        $service = new YaumiyahTargetService();

        $this->assertSame(422, $service->update($user, ['qiyam' => 8])['status']);
        $this->assertSame(422, $service->update($user, ['qiyam' => -1])['status']);
        $this->assertSame(422, $service->update($user, ['unknown' => 1])['status']);
        $this->assertSame(422, $service->update($user, ['jamaah' => 4])['status']);
        $this->assertSame(422, $service->update($user, [])['status']);

        // Bukan peserta: pembina ditolak 403 (FR-YMY-04).
        $mentor = $this->makeUser('mentor', 'admin');
        $this->assertSame(403, $service->get($mentor)['status']);
    }

    // -----------------------------------------------------------------------
    // FR-YMY-01/02/03/09; BR-05, BR-06; UAT-06, UAT-13
    // -----------------------------------------------------------------------

    public function testDailyLogAcceptsTodayAndYesterdayAndRejectsFutureAndHMinus2(): void
    {
        // 2027-01-06 10:00 lokal Jakarta.
        TimeService::freeze('2027-01-06 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $user    = $this->makeParticipant($groupId, 'budi', '2027-01-01');
        $this->ensureCycle($groupId, '2027-01-06');

        $service = new YaumiyahLogService();

        $today = $service->patchLog($user, '2027-01-06', ['row_version' => 0, 'jamaah' => 4]);
        $this->assertTrue($today['ok']);
        $this->assertSame(1, $today['data']['row_version']);
        $this->assertSame(4, $today['data']['jamaah']);
        // BR-21: komponen yang tidak diisi tetap kosong, bukan 0.
        $this->assertNull($today['data']['qiyam']);

        $yesterday = $service->patchLog($user, '2027-01-05', ['row_version' => 0, 'qiyam' => 1]);
        $this->assertTrue($yesterday['ok']);
        $this->assertSame(1, $yesterday['data']['qiyam']);

        $future = $service->patchLog($user, '2027-01-07', ['row_version' => 0, 'jamaah' => 1]);
        $this->assertFalse($future['ok']);
        $this->assertSame('FUTURE_DATE', $future['error']);
        $this->assertSame(422, $future['status']);

        $locked = $service->patchLog($user, '2027-01-04', ['row_version' => 0, 'jamaah' => 1]);
        $this->assertFalse($locked['ok']);
        $this->assertSame('LOG_LOCKED', $locked['error']);
        $this->assertSame(403, $locked['status']);
    }

    public function testStaleRowVersionReturns409WithFreshData(): void
    {
        TimeService::freeze('2027-01-06 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $user    = $this->makeParticipant($groupId, 'budi', '2027-01-01');
        $this->ensureCycle($groupId, '2027-01-06');

        $service = new YaumiyahLogService();

        $first = $service->patchLog($user, '2027-01-06', [
            'row_version' => 0,
            'jamaah'      => 4,
            'matsurat_am' => true,
        ]);
        $this->assertTrue($first['ok']);
        $this->assertTrue($first['data']['matsurat_am']);

        // Perangkat kedua masih memegang row_version 0 (UAT-13).
        $stale = $service->patchLog($user, '2027-01-06', ['row_version' => 0, 'jamaah' => 3]);

        $this->assertFalse($stale['ok']);
        $this->assertSame(409, $stale['status']);
        $this->assertSame('VERSION_CONFLICT', $stale['error']);
        $this->assertSame(1, $stale['data']['row_version']);
        $this->assertSame(4, $stale['data']['jamaah']);

        $next = $service->patchLog($user, '2027-01-06', [
            'row_version' => 1,
            'jamaah'      => 3,
        ]);
        $this->assertTrue($next['ok']);
        $this->assertSame(2, $next['data']['row_version']);
        $this->assertSame(3, $next['data']['jamaah']);
        // Kolom lain tidak ikut berubah (simpan per kolom).
        $this->assertTrue($next['data']['matsurat_am']);
    }

    public function testLogValuesOutsideBr05RangesAreRejected(): void
    {
        TimeService::freeze('2027-01-06 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $user    = $this->makeParticipant($groupId, 'budi', '2027-01-01');
        $this->ensureCycle($groupId, '2027-01-06');

        $service = new YaumiyahLogService();

        $tooMany = $service->patchLog($user, '2027-01-06', ['row_version' => 0, 'jamaah' => 6]);
        $this->assertSame(422, $tooMany['status']);
        $this->assertArrayHasKey('jamaah', $tooMany['fields']);

        $boolean = $service->patchLog($user, '2027-01-06', ['row_version' => 0, 'dhuha' => 2]);
        $this->assertSame(422, $boolean['status']);
        $this->assertArrayHasKey('dhuha', $boolean['fields']);

        $unknown = $service->patchLog($user, '2027-01-06', ['row_version' => 0, 'foo' => 1]);
        $this->assertSame(422, $unknown['status']);

        $noVersion = $service->patchLog($user, '2027-01-06', ['jamaah' => 1]);
        $this->assertSame(422, $noVersion['status']);
        $this->assertArrayHasKey('row_version', $noVersion['fields']);
    }

    public function testLogRejectedWhenNotParticipantOnThatDate(): void
    {
        TimeService::freeze('2027-01-06 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $user    = $this->makeParticipant($groupId, 'budi', '2027-01-08');
        $this->ensureCycle($groupId, '2027-01-06');

        $result = (new YaumiyahLogService())->patchLog($user, '2027-01-06', ['row_version' => 0, 'jamaah' => 1]);

        $this->assertFalse($result['ok']);
        $this->assertSame('NOT_PARTICIPANT', $result['error']);
        $this->assertSame(422, $result['status']);
    }

    // -----------------------------------------------------------------------
    // FR-YMY-09: tilawah idempotency, batas halaman, kunci hapus
    // -----------------------------------------------------------------------

    public function testTilawahEntryIsIdempotentAndBoundedByMushafPages(): void
    {
        TimeService::freeze('2027-01-06 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $user    = $this->makeParticipant($groupId, 'budi', '2027-01-01');
        $this->ensureCycle($groupId, '2027-01-06');
        $this->setSetting('mushaf_total_pages', '20');

        $service = new YaumiyahLogService();

        $first = $service->addTilawah($user, [
            'log_date'        => '2027-01-06',
            'pages'           => 5,
            'idempotency_key' => 'tilawah-1',
        ]);
        $this->assertTrue($first['ok']);
        $this->assertFalse($first['replay']);
        $this->assertSame(201, $first['status']);

        // Kiriman ulang kunci sama tidak menggandakan.
        $replay = $service->addTilawah($user, [
            'log_date'        => '2027-01-06',
            'pages'           => 5,
            'idempotency_key' => 'tilawah-1',
        ]);
        $this->assertTrue($replay['ok']);
        $this->assertTrue($replay['replay']);
        $this->assertSame(200, $replay['status']);
        $this->assertSame(1, db_connect()->table('tilawah_entries')->where('user_id', (int) $user['id'])->countAllResults());

        $conflict = $service->addTilawah($user, [
            'log_date'        => '2027-01-06',
            'pages'           => 6,
            'idempotency_key' => 'tilawah-1',
        ]);
        $this->assertFalse($conflict['ok']);
        $this->assertSame(409, $conflict['status']);
        $this->assertSame('IDEMPOTENCY_CONFLICT', $conflict['error']);

        $overPage = $service->addTilawah($user, [
            'log_date'        => '2027-01-06',
            'pages'           => 21,
            'idempotency_key' => 'tilawah-2',
        ]);
        $this->assertSame(422, $overPage['status']);

        $totalOver = $service->addTilawah($user, [
            'log_date'        => '2027-01-06',
            'pages'           => 16,
            'idempotency_key' => 'tilawah-3',
        ]);
        $this->assertSame(422, $totalOver['status']);
    }

    public function testDeletingTilawahFromHMinus2IsLockedAndUsesSoftDelete(): void
    {
        TimeService::freeze('2027-01-08 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $user    = $this->makeParticipant($groupId, 'budi', '2027-01-01');
        $this->ensureCycle($groupId, '2027-01-06');
        $this->setSetting('mushaf_total_pages', '20');

        $service = new YaumiyahLogService();

        // Entri dibuat untuk H-2 (6 Jan, hari ini 8 Jan).
        $created = $service->addTilawah($user, [
            'log_date'        => '2027-01-06',
            'pages'           => 4,
            'idempotency_key' => 'old-entry',
        ]);
        // Hari ini adalah H-2 untuk 6 Jan, jadi pembuatan pun sudah terkunci.
        $this->assertSame(403, $created['status']);

        // Buat langsung sebagai data lama untuk menguji penghapusan.
        $now = TimeService::toStorage(TimeService::now());
        db_connect()->table('tilawah_entries')->insert([
            'user_id'           => (int) $user['id'],
            'log_date'          => '2027-01-06',
            'group_id_snapshot' => $groupId,
            'pages'             => 4,
            'source'            => 'mushaf',
            'idempotency_key'   => 'old-entry',
            'deleted_at'        => null,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);
        $entryId = (int) db_connect()->insertID();

        $locked = $service->deleteTilawah($user, $entryId);
        $this->assertFalse($locked['ok']);
        $this->assertSame('LOG_LOCKED', $locked['error']);
        $this->assertSame(403, $locked['status']);

        $row = db_connect()->table('tilawah_entries')->where('id', $entryId)->get()->getRowArray();
        $this->assertNull($row['deleted_at']);

        // Hari ini (8 Jan) boleh dihapus dengan soft delete.
        $today = $service->addTilawah($user, [
            'log_date'        => '2027-01-08',
            'pages'           => 2,
            'idempotency_key' => 'today-entry',
        ]);
        $this->assertTrue($today['ok']);

        $deleted = $service->deleteTilawah($user, (int) $today['data']['id']);
        $this->assertTrue($deleted['ok']);

        $row = db_connect()->table('tilawah_entries')->where('id', (int) $today['data']['id'])->get()->getRowArray();
        $this->assertNotNull($row['deleted_at']);
    }

    // -----------------------------------------------------------------------
    // FR-YMY-05/07; BR-04, BR-06, BR-20: halangan
    // -----------------------------------------------------------------------

    public function testHalanganPeriodsFollowBoundsOverlapAndGenderConsentRules(): void
    {
        // 2027-01-10 (Minggu) lokal; siklus 5-11 Januari; batas awal 5 Jan.
        TimeService::freeze('2027-01-10 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $siti    = $this->makeParticipant($groupId, 'siti', '2027-01-01', 'P');
        $budi    = $this->makeParticipant($groupId, 'budi', '2027-01-01', 'L');
        $this->ensureCycle($groupId, '2027-01-10');

        $service = new YaumiyahHalanganService();

        // Perempuan tanpa persetujuan halangan ditolak 403.
        $noConsent = $service->create($siti, ['start_date' => '2027-01-06', 'end_date' => '2027-01-08']);
        $this->assertSame(403, $noConsent['status']);
        $this->assertSame('HALANGAN_CONSENT_REQUIRED', $noConsent['error']);

        (new ConsentService())->grant((int) $siti['id'], 'halangan');

        // Laki-laki ditolak 403.
        $male = $service->list($budi);
        $this->assertSame(403, $male['status']);

        $created = $service->create($siti, ['start_date' => '2027-01-06', 'end_date' => '2027-01-08']);
        $this->assertTrue($created['ok']);
        $this->assertSame('2027-01-06', $created['data']['start_date']);

        // Tumpang tindih ditolak 422.
        $overlap = $service->create($siti, ['start_date' => '2027-01-08', 'end_date' => '2027-01-09']);
        $this->assertSame(422, $overlap['status']);
        $this->assertSame('HALANGAN_OVERLAP', $overlap['error']);

        // Di luar batas awal (sebelum 5 Jan) ditolak 403.
        $tooOld = $service->create($siti, ['start_date' => '2027-01-03', 'end_date' => '2027-01-04']);
        $this->assertSame(403, $tooOld['status']);
        $this->assertSame('HALANGAN_LOCKED', $tooOld['error']);

        // Tanggal depan ditolak 422.
        $future = $service->create($siti, ['start_date' => '2027-01-11']);
        $this->assertSame(422, $future['status']);
        $this->assertSame('FUTURE_DATE', $future['error']);

        // Periode terbuka boleh, asal tidak tumpang tindih.
        $open = $service->create($siti, ['start_date' => '2027-01-09', 'end_date' => null]);
        $this->assertTrue($open['ok']);
        $this->assertTrue($open['data']['is_open']);

        // Memendekkan periode yang mulai tidak diubah tetap boleh.
        $shortened = $service->update($siti, (int) $created['data']['id'], ['end_date' => '2027-01-07']);
        $this->assertTrue($shortened['ok']);
        $this->assertSame('2027-01-07', $shortened['data']['end_date']);

        // Menghapus periode yang dimulai sebelum batas awal ditolak 403.
        $lockedDelete = $service->delete($siti, (int) $open['data']['id']);
        // 9 Jan masih di dalam batas awal (5 Jan) -> boleh.
        $this->assertTrue($lockedDelete['ok']);

        // Periode bulan lalu tidak dapat dihapus (UAT-22).
        TimeService::freeze('2027-01-25 03:00:00');
        $this->ensureCycle($groupId, '2027-01-25');

        $oldId = (int) db_connect()->table('halangan_periods')->insert([
            'user_id'    => (int) $siti['id'],
            'start_date' => '2026-12-20',
            'end_date'   => '2026-12-22',
            'deleted_at' => null,
            'created_at' => TimeService::toStorage(TimeService::now()),
            'updated_at' => TimeService::toStorage(TimeService::now()),
        ]);
        $oldId = (int) db_connect()->insertID();

        $oldDelete = $service->delete($siti, $oldId);
        $this->assertSame(403, $oldDelete['status']);
        $this->assertSame('HALANGAN_LOCKED', $oldDelete['error']);
    }

    public function testWithdrawingHalanganConsentPermanentlyDeletesPeriodsAndRecalculates(): void
    {
        TimeService::freeze('2027-01-10 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $siti    = $this->makeParticipant($groupId, 'siti', '2027-01-01', 'P');
        $this->ensureCycle($groupId, '2027-01-10');

        (new ConsentService())->grant((int) $siti['id'], 'halangan');

        $halangan = new YaumiyahHalanganService();
        $created  = $halangan->create($siti, ['start_date' => '2027-01-06', 'end_date' => '2027-01-08']);
        $this->assertTrue($created['ok']);

        $summaryBefore = (new YaumiyahSummaryService())->summary($siti);
        $this->assertSame(7, $summaryBefore['data']['eligible_days']);
        $this->assertSame(3, $summaryBefore['data']['halangan_days']);
        $this->assertSame(20, $summaryBefore['data']['components']['jamaah']['adjusted_target']);

        $revoked = (new ConsentService())->revoke((int) $siti['id'], 'halangan');
        $this->assertTrue($revoked['ok']);

        // BR-20: seluruh periode dihapus permanen (bukan soft delete).
        $this->assertSame(0, db_connect()->table('halangan_periods')->where('user_id', (int) $siti['id'])->countAllResults());

        $summary = (new YaumiyahSummaryService())->summary($siti);
        $this->assertSame(7, $summary['data']['eligible_days']);
        $this->assertSame(0, $summary['data']['halangan_days']);
        $this->assertSame(35, $summary['data']['components']['jamaah']['adjusted_target']);

        // Fitur mati sesudah persetujuan dicabut.
        $this->assertSame(403, $halangan->list($siti)['status']);
    }

    // -----------------------------------------------------------------------
    // BR-04/05, BR-11, BR-16, BR-21: perhitungan (contoh acuan & UAT)
    // -----------------------------------------------------------------------

    public function testNewParticipantAndThreeDayHalanganBothGetJamaahDivisor20(): void
    {
        // Siklus penuh 5-11 Januari 2027; hari ini 11 Jan (siklus berjalan).
        TimeService::freeze('2027-01-11 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $siti    = $this->makeParticipant($groupId, 'siti', '2027-01-05', 'P');
        $budi    = $this->makeParticipant($groupId, 'budi', '2027-01-08', 'L');
        $this->ensureCycle($groupId, '2027-01-11');

        (new ConsentService())->grant((int) $siti['id'], 'halangan');
        $halangan = new YaumiyahHalanganService();
        $this->assertTrue($halangan->create($siti, ['start_date' => '2027-01-06', 'end_date' => '2027-01-08'])['ok']);

        $summary = new YaumiyahSummaryService();

        $sitiSummary = $summary->summary($siti);
        $this->assertTrue($sitiSummary['ok']);
        $this->assertSame(7, $sitiSummary['data']['eligible_days']);
        $this->assertSame(3, $sitiSummary['data']['halangan_days']);
        $this->assertSame(20, $sitiSummary['data']['components']['jamaah']['adjusted_target']);

        $budiSummary = $summary->summary($budi);
        $this->assertTrue($budiSummary['ok']);
        $this->assertSame(4, $budiSummary['data']['eligible_days']);
        $this->assertSame(0, $budiSummary['data']['halangan_days']);
        $this->assertSame(20, $budiSummary['data']['components']['jamaah']['adjusted_target']);
    }

    public function testTilawahDuringHalanganAdjustsTargetAndAchievement(): void
    {
        TimeService::freeze('2027-01-11 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $siti    = $this->makeParticipant($groupId, 'siti', '2027-01-01', 'P');
        $cycle   = $this->ensureCycle($groupId, '2027-01-11');
        $this->setSetting('mushaf_total_pages', '20');
        $this->setTargetDirect((int) $siti['id'], 'tilawah', 70, (string) $cycle['start_date']);

        (new ConsentService())->grant((int) $siti['id'], 'halangan');
        $halangan = new YaumiyahHalanganService();
        // Halangan 3 hari -> sisa 4 hari; target 70 x 4/7 = 40.
        $this->assertTrue($halangan->create($siti, ['start_date' => '2027-01-06', 'end_date' => '2027-01-08'])['ok']);

        $logs = new YaumiyahLogService();
        // Hamparan data masa lalu langsung ke basis data (melewati kunci H+1);
        // baca 24 halaman pada 4 hari yang tidak dikecualikan.
        $now = TimeService::toStorage(TimeService::now());

        foreach (['2027-01-05', '2027-01-09', '2027-01-10', '2027-01-11'] as $i => $date) {
            db_connect()->table('tilawah_entries')->insert([
                'user_id'           => (int) $siti['id'],
                'log_date'          => $date,
                'group_id_snapshot' => $groupId,
                'pages'             => 6,
                'source'            => 'mushaf',
                'idempotency_key'   => 't-' . $i,
                'deleted_at'        => null,
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);
        }

        $summary = (new YaumiyahSummaryService())->summary($siti);
        $this->assertSame(40.0, $summary['data']['components']['tilawah']['adjusted_target']);
        $this->assertSame(24, $summary['data']['components']['tilawah']['realization']);
        $this->assertEqualsWithDelta(60.0, $summary['data']['components']['tilawah']['achievement'], 0.0001);
        $this->assertSame('60%', $summary['data']['components']['tilawah']['label']);
    }

    public function testQiyamTargetIsRoundedOnceAfterSummingDays(): void
    {
        TimeService::freeze('2027-01-11 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $budi    = $this->makeParticipant($groupId, 'budi', '2027-01-08'); // 4 hari eligible
        $cycle   = $this->ensureCycle($groupId, '2027-01-11');
        $this->setTargetDirect((int) $budi['id'], 'qiyam', 3, (string) $cycle['start_date']);

        $logs = new YaumiyahLogService();

        // Qiyam selesai 2 dari target 3 x 4 / 7 = 1,714 -> target 2 -> 100%.
        TimeService::freeze('2027-01-09 03:00:00');
        $this->assertTrue($logs->patchLog($budi, '2027-01-09', ['row_version' => 0, 'qiyam' => 1])['ok']);
        TimeService::freeze('2027-01-10 03:00:00');
        $this->assertTrue($logs->patchLog($budi, '2027-01-10', ['row_version' => 0, 'qiyam' => 1])['ok']);
        TimeService::freeze('2027-01-11 03:00:00');

        $summary = (new YaumiyahSummaryService())->summary($budi);
        $this->assertSame(2, $summary['data']['components']['qiyam']['adjusted_target']);
        $this->assertSame(2, $summary['data']['components']['qiyam']['realization']);
        $this->assertSame(100.0, $summary['data']['components']['qiyam']['achievement']);
        $this->assertSame('100%', $summary['data']['components']['qiyam']['label']);
    }

    public function testHalanganForWholeCycleShowsDashWithoutError(): void
    {
        TimeService::freeze('2027-01-11 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $siti    = $this->makeParticipant($groupId, 'siti', '2027-01-01', 'P');
        $this->ensureCycle($groupId, '2027-01-11');

        (new ConsentService())->grant((int) $siti['id'], 'halangan');
        $this->assertTrue((new YaumiyahHalanganService())->create($siti, [
            'start_date' => '2027-01-05',
            'end_date'   => '2027-01-11',
        ])['ok']);

        $summary = (new YaumiyahSummaryService())->summary($siti);
        $this->assertTrue($summary['ok']);
        $this->assertSame(7, $summary['data']['eligible_days']);
        $this->assertSame(7, $summary['data']['halangan_days']);

        foreach (['jamaah', 'qiyam', 'dhuha', 'rawatib', 'fasting'] as $component) {
            $this->assertNull($summary['data']['components'][$component]['achievement']);
            $this->assertSame('—', $summary['data']['components'][$component]['label']);
            $this->assertFalse($summary['data']['components'][$component]['assessed']);
        }
    }

    public function testCrossYearTotalsSplitByCycleAndCalendarPeriod(): void
    {
        // Siklus 26 Des 2026 - 1 Jan 2027 (hari mentoring Jumat).
        TimeService::freeze('2027-01-02 03:00:00');

        $groupId = $this->makeGroup('Kelompok B', 'Asia/Jakarta', 5);
        $budi    = $this->makeParticipant($groupId, 'budi', '2026-12-01');
        $this->ensureCycle($groupId, '2026-12-26');

        $now = TimeService::toStorage(TimeService::now());

        foreach (['2026-12-26', '2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31'] as $date) {
            db_connect()->table('yaumiyah_daily_logs')->insert([
                'user_id' => (int) $budi['id'], 'log_date' => $date, 'group_id_snapshot' => $groupId,
                'jamaah' => 5, 'qiyam' => null, 'dhuha' => null, 'rawatib' => null,
                'matsurat_am' => null, 'matsurat_pm' => null, 'fasting' => null,
                'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        db_connect()->table('yaumiyah_daily_logs')->insert([
            'user_id' => (int) $budi['id'], 'log_date' => '2027-01-01', 'group_id_snapshot' => $groupId,
            'jamaah' => 4, 'qiyam' => null, 'dhuha' => null, 'rawatib' => null,
            'matsurat_am' => null, 'matsurat_pm' => null, 'fasting' => null,
            'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $calc = new \App\Services\YaumiyahCalculator();

        $cycle = $calc->compute((int) $budi['id'], $groupId, '2026-12-26', '2027-01-01');
        $dec   = $calc->compute((int) $budi['id'], $groupId, '2026-12-01', '2026-12-31');
        $jan   = $calc->compute((int) $budi['id'], $groupId, '2027-01-01', '2027-01-31');

        // UAT-16: siklus 34; kalender Desember 30 dan Januari 4.
        $this->assertSame(34, $cycle['components']['jamaah']['realization']);
        $this->assertSame(30, $dec['components']['jamaah']['realization']);
        $this->assertSame(4, $jan['components']['jamaah']['realization']);
        // Kalender bulanan memakai seluruh hari keanggotaan (31 hari).
        $this->assertSame(155, $dec['components']['jamaah']['adjusted_target']);
        $this->assertSame(155, $jan['components']['jamaah']['adjusted_target']);
        $this->assertSame(35, $cycle['components']['jamaah']['adjusted_target']);
    }

    // -----------------------------------------------------------------------
    // FR-YMY-06: statistik dan streak pribadi
    // -----------------------------------------------------------------------

    public function testStreakSkipsHalanganDaysAndIsPersonal(): void
    {
        TimeService::freeze('2027-01-11 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $budi    = $this->makeParticipant($groupId, 'budi', '2027-01-05');
        $other   = $this->makeParticipant($groupId, 'ahmad', '2027-01-05');
        $this->ensureCycle($groupId, '2027-01-11');

        $now = TimeService::toStorage(TimeService::now());
        db_connect()->table('halangan_periods')->insert([
            'user_id'    => (int) $budi['id'],
            'start_date' => '2027-01-07',
            'end_date'   => '2027-01-07',
            'deleted_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (['2027-01-05', '2027-01-06', '2027-01-08', '2027-01-09', '2027-01-10', '2027-01-11'] as $date) {
            db_connect()->table('yaumiyah_daily_logs')->insert([
                'user_id' => (int) $budi['id'], 'log_date' => $date, 'group_id_snapshot' => $groupId,
                'jamaah' => null, 'qiyam' => 1, 'dhuha' => null, 'rawatib' => null,
                'matsurat_am' => null, 'matsurat_pm' => null, 'fasting' => null,
                'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Data peserta lain tidak mempengaruhi statistik pribadi.
        db_connect()->table('yaumiyah_daily_logs')->insert([
            'user_id' => (int) $other['id'], 'log_date' => '2027-01-05', 'group_id_snapshot' => $groupId,
            'jamaah' => null, 'qiyam' => 1, 'dhuha' => null, 'rawatib' => null,
            'matsurat_am' => null, 'matsurat_pm' => null, 'fasting' => null,
            'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $stats = (new YaumiyahSummaryService())->stats($budi);
        $this->assertTrue($stats['ok']);
        $this->assertSame(6, $stats['data']['streak']);
        $this->assertSame(6, $stats['data']['longest_streak']);
        $this->assertSame(1, $stats['data']['halangan_days']);
        $this->assertArrayNotHasKey('leaderboard', $stats['data']);
    }

    // -----------------------------------------------------------------------
    // FR-RPT-01/02/03/06; BR-11, BR-18, BR-19; UAT-10, UAT-22
    // -----------------------------------------------------------------------

    public function testMentorReportOnlyFinalAndSnapshotsWithConsentAwarePresentation(): void
    {
        // 13 Jan 2027: siklus 5-11 Jan sudah Final (sesudah 12 Jan 23.59).
        TimeService::freeze('2027-01-13 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $ahmad = $this->makeParticipant($groupId, 'ahmad', '2027-01-05', 'L', 'Ahmad');
        $siti  = $this->makeParticipant($groupId, 'siti', '2027-01-05', 'P', 'Siti');
        $nadia = $this->makeParticipant($groupId, 'nadia', '2027-01-05', 'P', 'Nadia');

        $cycle = $this->ensureCycle($groupId, '2027-01-11');

        foreach ([$ahmad, $siti, $nadia] as $user) {
            $this->setTargetDirect((int) $user['id'], 'qiyam', 7, (string) $cycle['start_date']);
        }

        $now = TimeService::toStorage(TimeService::now());

        // Ahmad: jamaah 5 tiap hari (35/35 = 100%), qiyam 7/7 = 100%.
        for ($d = 5; $d <= 11; $d++) {
            db_connect()->table('yaumiyah_daily_logs')->insert([
                'user_id' => (int) $ahmad['id'], 'log_date' => sprintf('2027-01-%02d', $d),
                'group_id_snapshot' => $groupId, 'jamaah' => 5, 'qiyam' => 1,
                'dhuha' => null, 'rawatib' => null, 'matsurat_am' => null, 'matsurat_pm' => null,
                'fasting' => null, 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Siti (perempuan tanpa exact_percentage): halangan 6-8 Jan, jamaah 3
        // tiap hari. Hari dikecualikan 3 -> sisa 4 hari; target 20, realisasi 12 = 60%.
        db_connect()->table('halangan_periods')->insert([
            'user_id' => (int) $siti['id'], 'start_date' => '2027-01-06', 'end_date' => '2027-01-08',
            'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);

        for ($d = 5; $d <= 11; $d++) {
            db_connect()->table('yaumiyah_daily_logs')->insert([
                'user_id' => (int) $siti['id'], 'log_date' => sprintf('2027-01-%02d', $d),
                'group_id_snapshot' => $groupId, 'jamaah' => 3, 'qiyam' => 0,
                'dhuha' => null, 'rawatib' => null, 'matsurat_am' => null, 'matsurat_pm' => null,
                'fasting' => null, 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Nadia (perempuan dengan exact_percentage): jamaah 2 tiap hari = 40%.
        (new ConsentService())->grant((int) $nadia['id'], 'exact_percentage');

        for ($d = 5; $d <= 11; $d++) {
            db_connect()->table('yaumiyah_daily_logs')->insert([
                'user_id' => (int) $nadia['id'], 'log_date' => sprintf('2027-01-%02d', $d),
                'group_id_snapshot' => $groupId, 'jamaah' => 2, 'qiyam' => 0,
                'dhuha' => null, 'rawatib' => null, 'matsurat_am' => null, 'matsurat_pm' => null,
                'fasting' => null, 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $reports = new YaumiyahReportService();

        // Sebelum Final (12 Jan masih Sementara) pembina ditolak.
        TimeService::freeze('2027-01-12 03:00:00');
        $early = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertFalse($early['ok']);
        $this->assertSame(409, $early['status']);
        $this->assertSame('PERIOD_NOT_FINAL', $early['error']);

        TimeService::freeze('2027-01-13 03:00:00');

        $built = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertTrue($built['ok']);
        $report = $built['report'];

        $this->assertSame('Final', $report['status_label']);
        $this->assertSame(3, $report['participants']);

        $rows = [];

        foreach ($report['rows'] as $row) {
            $rows[(int) $row['user_id']] = $row;
        }

        // Laki-laki: persentase tepat.
        $this->assertSame('100%', $rows[(int) $ahmad['id']]['components']['jamaah']['label']);
        $this->assertSame(100.0, $rows[(int) $ahmad['id']]['components']['jamaah']['exact']);

        // Perempuan tanpa persetujuan: kategori, tanpa angka tepat.
        $this->assertSame('50–79%', $rows[(int) $siti['id']]['components']['jamaah']['label']);
        $this->assertArrayNotHasKey('exact', $rows[(int) $siti['id']]['components']['jamaah']);
        $this->assertSame('<50%', $rows[(int) $siti['id']]['components']['qiyam']['label']);

        // Perempuan dengan persetujuan: persentase tepat.
        $this->assertSame('40%', $rows[(int) $nadia['id']]['components']['jamaah']['label']);
        $this->assertSame(40.0, $rows[(int) $nadia['id']]['components']['jamaah']['exact']);

        // Ringkasan kelompok: jumlah orang per kategori, tanpa rata-rata.
        $this->assertSame(1, $report['summary']['jamaah']['<50%']);
        $this->assertSame(1, $report['summary']['jamaah']['50–79%']);
        $this->assertSame(1, $report['summary']['jamaah']['≥80%']);
        $this->assertSame(0, $report['summary']['jamaah']['tidak_dinilai']);
        $this->assertArrayNotHasKey('average', $report['summary']['jamaah']);

        // BR-18: snapshot tersimpan satu per peserta.
        $this->assertSame(3, db_connect()->table('report_snapshots')->where('group_id', $groupId)->countAllResults());

        // Pembekuan: perubahan pengaturan/zona waktu tidak menghitung ulang.
        $this->setSetting('halangan_excludes_tilawah', '0', '2027-01-01');
        db_connect()->table('groups')->where('id', $groupId)->update(['timezone' => 'Asia/Jayapura']);

        $again = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertTrue($again['ok']);
        $this->assertSame('Final', $again['report']['status_label']);
        $this->assertSame(3, db_connect()->table('report_snapshots')->where('group_id', $groupId)->countAllResults());

        // Persetujuan exact_percentage diubah saat tampil, bukan saat snapshot.
        (new ConsentService())->grant((int) $siti['id'], 'exact_percentage');
        $withConsent = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $rowsWith = [];

        foreach ($withConsent['report']['rows'] as $row) {
            $rowsWith[(int) $row['user_id']] = $row;
        }

        $this->assertSame('60%', $rowsWith[(int) $siti['id']]['components']['jamaah']['label']);
        $this->assertArrayHasKey('exact', $rowsWith[(int) $siti['id']]['components']['jamaah']);

        (new ConsentService())->revoke((int) $siti['id'], 'exact_percentage');
        $afterRevoke = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $rowsAfter = [];

        foreach ($afterRevoke['report']['rows'] as $row) {
            $rowsAfter[(int) $row['user_id']] = $row;
        }

        $this->assertSame('50–79%', $rowsAfter[(int) $siti['id']]['components']['jamaah']['label']);
        $this->assertArrayNotHasKey('exact', $rowsAfter[(int) $siti['id']]['components']['jamaah']);
        $this->assertSame(3, db_connect()->table('report_snapshots')->where('group_id', $groupId)->countAllResults());

        // Koreksi data sesudah Final membuat versi snapshot baru.
        db_connect()->table('yaumiyah_daily_logs')
            ->where('user_id', (int) $ahmad['id'])
            ->where('log_date', '2027-01-05')
            ->update(['jamaah' => 4]);

        $corrected = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertTrue($corrected['ok']);
        $this->assertSame('Final (dikoreksi)', $corrected['report']['status_label']);

        $rowsCorrected = [];

        foreach ($corrected['report']['rows'] as $row) {
            $rowsCorrected[(int) $row['user_id']] = $row;
        }

        $this->assertSame(2, db_connect()->table('report_snapshots')
            ->where('group_id', $groupId)
            ->where('user_id', (int) $ahmad['id'])
            ->countAllResults());
        $this->assertEqualsWithDelta(97.14, $rowsCorrected[(int) $ahmad['id']]['components']['jamaah']['exact'], 0.001);
    }

    public function testReportRespectsGroupScopeAndNeverExposesHalanganDetails(): void
    {
        TimeService::freeze('2027-01-13 03:00:00');

        $groupId  = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $otherGrp = $this->makeGroup('Kelompok Lain', 'Asia/Jakarta', 1);
        $mentor   = $this->makeUser('mentor', 'admin');
        $other    = $this->makeUser('mentor2', 'admin');
        $this->assignMentor($groupId, $mentor['id']);
        $this->assignMentor($otherGrp, $other['id']);

        $siti = $this->makeParticipant($groupId, 'siti', '2027-01-05', 'P', 'Siti');
        $this->ensureCycle($groupId, '2027-01-11');

        $now = TimeService::toStorage(TimeService::now());
        db_connect()->table('halangan_periods')->insert([
            'user_id' => (int) $siti['id'], 'start_date' => '2027-01-06', 'end_date' => '2027-01-08',
            'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $reports = new YaumiyahReportService();

        // Kelompok di luar cakupan -> 404 (SEC-02).
        $outside = $reports->build($other, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertSame(404, $outside['status']);

        $result = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertTrue($result['ok']);
        $encoded = json_encode($result['report'], JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('2027-01-06', $encoded);
        $this->assertStringNotContainsString('halangan_days', $encoded);
        $this->assertStringNotContainsString('"days"', $encoded);
        $this->assertStringNotContainsString('adjusted_target', $encoded);
        $this->assertStringNotContainsString('mentor', $encoded);

        // Ekspor UAT-10: tanpa U code, tanggal halangan, jumlah hari, pembagi.
        $export = new YaumiyahReportExportService();
        $xlsx   = $export->export($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11', 'xlsx');
        $this->assertTrue($xlsx['ok']);
        $this->assertStringContainsString('Siti', $xlsx['binary']);
        $this->assertStringNotContainsString('2027-01-06', $xlsx['binary']);
        $this->assertStringNotContainsString('U-', $xlsx['binary']);
        $this->assertStringNotContainsString('pembagi', mb_strtolower($xlsx['binary']));
        $this->assertStringNotContainsString('jumlah hari', mb_strtolower($xlsx['binary']));

        $pdf = $export->export($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11', 'pdf');
        $this->assertTrue($pdf['ok']);
        $this->assertStringStartsWith('%PDF', $pdf['binary']);

        // Unduhan tercatat di audit_logs (FR-RPT-03).
        $logs = db_connect()->table('audit_logs')
            ->where('action', 'export_generated')
            ->where('object_type', 'yaumiyah_report')
            ->countAllResults();
        $this->assertSame(2, $logs);
    }

    public function testFinalReportStaysUnchangedWhenOlderTilawahDeleteIsLocked(): void
    {
        TimeService::freeze('2027-01-13 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);
        $budi    = $this->makeParticipant($groupId, 'budi', '2027-01-05');
        $cycle   = $this->ensureCycle($groupId, '2027-01-11');

        $this->setSetting('mushaf_total_pages', '20');
        $this->setTargetDirect((int) $budi['id'], 'tilawah', 70, (string) $cycle['start_date']);

        $now = TimeService::toStorage(TimeService::now());
        db_connect()->table('tilawah_entries')->insert([
            'user_id' => (int) $budi['id'], 'log_date' => '2027-01-06', 'group_id_snapshot' => $groupId,
            'pages' => 10, 'source' => 'mushaf', 'idempotency_key' => 'final-entry',
            'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $entryId = (int) db_connect()->insertID();

        $reports = new YaumiyahReportService();
        $before  = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertTrue($before['ok']);
        $labelBefore = $before['report']['rows'][0]['components']['tilawah']['label'];

        // UAT-22: hapus entri tilawah H-2 ditolak 403.
        $delete = (new YaumiyahLogService())->deleteTilawah($budi, $entryId);
        $this->assertSame(403, $delete['status']);

        $after = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertTrue($after['ok']);
        $this->assertSame($labelBefore, $after['report']['rows'][0]['components']['tilawah']['label']);
        $this->assertSame('Final', $after['report']['status_label']);
        $this->assertSame(1, db_connect()->table('report_snapshots')->where('group_id', $groupId)->countAllResults());
    }

    public function testWithdrawingHalanganConsentKeepsFinalSnapshotButRecalculatesNonFinal(): void
    {
        TimeService::freeze('2027-01-13 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);
        $siti = $this->makeParticipant($groupId, 'siti', '2027-01-05', 'P', 'Siti');
        $this->ensureCycle($groupId, '2027-01-11');
        (new ConsentService())->grant((int) $siti['id'], 'halangan');

        $now = TimeService::toStorage(TimeService::now());
        db_connect()->table('halangan_periods')->insert([
            'user_id' => (int) $siti['id'], 'start_date' => '2027-01-06', 'end_date' => '2027-01-08',
            'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);

        for ($d = 5; $d <= 11; $d++) {
            db_connect()->table('yaumiyah_daily_logs')->insert([
                'user_id' => (int) $siti['id'], 'log_date' => sprintf('2027-01-%02d', $d),
                'group_id_snapshot' => $groupId, 'jamaah' => 3, 'qiyam' => null,
                'dhuha' => null, 'rawatib' => null, 'matsurat_am' => null, 'matsurat_pm' => null,
                'fasting' => null, 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $reports = new YaumiyahReportService();
        $first   = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertTrue($first['ok']);
        $labelBefore = $first['report']['rows'][0]['components']['jamaah']['label'];
        $this->assertSame('50–79%', $labelBefore);
        $this->assertSame(1, db_connect()->table('report_snapshots')->countAllResults());

        // Periode belum Final (ringkasan peserta) memakai halangan.
        $summary = new YaumiyahSummaryService();
        $before  = $summary->summary($siti, ['from' => '2027-01-05', 'to' => '2027-01-11']);
        $this->assertSame(3, $before['data']['halangan_days']);
        $this->assertSame(20, $before['data']['components']['jamaah']['adjusted_target']);

        $revoked = (new ConsentService())->revoke((int) $siti['id'], 'halangan');
        $this->assertTrue($revoked['ok']);
        $this->assertSame(0, db_connect()->table('halangan_periods')->where('user_id', (int) $siti['id'])->countAllResults());

        // BR-20: periode belum Final dihitung ulang tanpa halangan.
        $after = $summary->summary($siti, ['from' => '2027-01-05', 'to' => '2027-01-11']);
        $this->assertSame(0, $after['data']['halangan_days']);
        $this->assertSame(35, $after['data']['components']['jamaah']['adjusted_target']);
        $this->assertSame(21, $after['data']['components']['jamaah']['realization']);
        $this->assertEqualsWithDelta(60.0, $after['data']['components']['jamaah']['achievement'], 0.0001);

        // BR-20: snapshot Final tetap, bukan versi koreksi baru.
        $again = $reports->build($mentor, $groupId, 'cycle', '2027-01-05', '2027-01-11');
        $this->assertTrue($again['ok']);
        $this->assertSame('Final', $again['report']['status_label']);
        $this->assertSame($labelBefore, $again['report']['rows'][0]['components']['jamaah']['label']);
        $this->assertSame(1, db_connect()->table('report_snapshots')->countAllResults());
    }

    public function testFreezeDueIsIdempotentAndCoversMonthlyPeriods(): void
    {
        TimeService::freeze('2027-01-13 03:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);
        $this->makeParticipant($groupId, 'budi', '2027-01-05');
        $this->ensureCycle($groupId, '2027-01-11');

        $reports = new YaumiyahReportService();

        $first = $reports->freezeDue();
        $this->assertSame(1, $first['snapshots']);
        $this->assertSame(1, db_connect()->table('report_snapshots')->countAllResults());

        $second = $reports->freezeDue();
        $this->assertSame(0, $second['snapshots']);
        $this->assertSame(1, db_connect()->table('report_snapshots')->countAllResults());

        // Bulan Januari 2027 baru Final sesudah siklus yang memuat 31 Jan
        // (berakhir 1 Feb) selesai + 1 hari.
        $early = $reports->build($mentor, $groupId, 'monthly', '2027-01-01', '2027-01-31');
        $this->assertSame(409, $early['status']);
        $this->assertSame('PERIOD_NOT_FINAL', $early['error']);

        TimeService::freeze('2027-02-03 03:00:00');

        $monthly = $reports->build($mentor, $groupId, 'monthly', '2027-01-01', '2027-01-31');
        $this->assertTrue($monthly['ok']);
        $this->assertSame('Final', $monthly['report']['status_label']);
        $this->assertSame(1, $monthly['report']['participants']);
        $this->assertSame(2, db_connect()->table('report_snapshots')->countAllResults());

        $third = $reports->freezeDue();
        // Bulan Januari membuka siklus 12-18, 19-25, 26 Jan-1 Feb yang belum
        // punya snapshot siklus; pembekuan harian mengejar ketiganya.
        $this->assertSame(3, $third['snapshots']);
        $this->assertSame(5, db_connect()->table('report_snapshots')->countAllResults());

        $fourth = $reports->freezeDue();
        $this->assertSame(0, $fourth['snapshots']);
        $this->assertSame(5, db_connect()->table('report_snapshots')->countAllResults());
    }

    public function testLogsCarryGroupSnapshotAcrossMoveAndEachGroupReportsOwnSegment(): void
    {
        TimeService::freeze('2027-01-08 03:00:00');

        $groupA = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $groupB = $this->makeGroup('Kelompok B', 'Asia/Jakarta', 1);

        $user = $this->makeUser('budi', 'user');
        $this->addMembership((int) $user['id'], $groupA, '2027-01-05', '2027-01-07');
        $this->addMembership((int) $user['id'], $groupB, '2027-01-08', null);

        $logs = new YaumiyahLogService();

        // 7 Jan adalah H-1 dan masih keanggotaan kelompok A.
        $old = $logs->patchLog($user, '2027-01-07', ['row_version' => 0, 'jamaah' => 5]);
        $this->assertTrue($old['ok']);
        $this->assertSame($groupA, $old['data']['group_id_snapshot']);

        // 8 Jan adalah hari ini dan sudah keanggotaan kelompok B.
        $new = $logs->patchLog($user, '2027-01-08', ['row_version' => 0, 'jamaah' => 4]);
        $this->assertTrue($new['ok']);
        $this->assertSame($groupB, $new['data']['group_id_snapshot']);

        $calc = new \App\Services\YaumiyahCalculator();

        $segmentA = $calc->compute((int) $user['id'], $groupA, '2027-01-05', '2027-01-11');
        $segmentB = $calc->compute((int) $user['id'], $groupB, '2027-01-05', '2027-01-11');

        // BR-16: tiap kelompok melaporkan segmennya sendiri.
        $this->assertSame(3, $segmentA['eligible_days']);
        $this->assertSame(15, $segmentA['components']['jamaah']['adjusted_target']);
        $this->assertSame(5, $segmentA['components']['jamaah']['realization']);

        $this->assertSame(4, $segmentB['eligible_days']);
        $this->assertSame(20, $segmentB['components']['jamaah']['adjusted_target']);
        $this->assertSame(4, $segmentB['components']['jamaah']['realization']);
    }
}
