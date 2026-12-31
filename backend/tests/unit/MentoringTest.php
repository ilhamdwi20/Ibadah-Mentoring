<?php

namespace Tests\Unit;

use App\Libraries\AttendanceStatus;
use App\Libraries\CycleService;
use App\Libraries\QrTokenService;
use App\Libraries\SessionPhase;
use App\Libraries\TimeService;
use App\Services\AttendanceReportService;
use App\Services\AttendanceService;
use App\Services\ReportExportService;
use App\Services\SessionService;
use Tests\Support\Fase1TestCase;

/**
 * Fase 2 - mentoring: sesi, QR, kehadiran, finalisasi, laporan.
 *
 * Cakupan: FR-MNT-01..14, FR-RPT-01/04/06, BR-03, BR-07..BR-11, BR-13, BR-17.
 */
final class MentoringTest extends Fase1TestCase
{
    // -----------------------------------------------------------------------
    // BR-03 / FR-MNT-01: siklus dan pembuatan sesi
    // -----------------------------------------------------------------------

    public function testSessionIsBoundToTheCycleContainingItsPlannedDate(): void
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1); // Senin
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        // 2026-01-07 adalah Rabu -> siklus berakhir Senin 2026-01-12.
        $result = (new SessionService())->create($mentor, [
            'group_id'     => $groupId,
            'title'        => 'Kajian',
            'planned_date' => '2026-01-07',
            'start_at'     => '2026-01-07 08:00',
            'end_at'       => '2026-01-07 10:00',
        ]);

        $this->assertTrue($result['ok']);

        $cycle = db_connect()->table('cycles')->where('id', $result['session']['cycle_id'])->get()->getRowArray();

        $this->assertNotNull($cycle);
        $this->assertSame('2026-01-06', $cycle['start_date']);
        $this->assertSame('2026-01-12', $cycle['end_date']);
    }

    public function testEndAtNotAfterStartAtIsRejected(): void
    {
        $groupId = $this->makeGroup();
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $result = (new SessionService())->create($mentor, [
            'group_id'     => $groupId,
            'title'        => 'Kajian',
            'planned_date' => '2026-01-07',
            'start_at'     => '2026-01-07 10:00',
            'end_at'       => '2026-01-07 10:00',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertArrayHasKey('end_at', $result['fields']);
    }

    public function testGraceEndIsFifteenMinutesAfterEnd(): void
    {
        $this->assertSame('2026-01-05 04:15:00', SessionPhase::graceEndFor('2026-01-05 04:00:00'));
    }

    // -----------------------------------------------------------------------
    // BR-08: fase sesi diturunkan dari waktu server
    // -----------------------------------------------------------------------

    public function testSessionPhaseFollowsTheClock(): void
    {
        $session = [
            'status'       => 'scheduled',
            'start_at'     => '2026-01-05 02:00:00',
            'end_at'       => '2026-01-05 04:00:00',
            'grace_end_at' => '2026-01-05 04:15:00',
        ];

        $this->assertSame(SessionPhase::BEFORE_OPEN, SessionPhase::of($session, TimeService::fromStorage('2026-01-05 01:29:59')));
        $this->assertSame(SessionPhase::OPEN, SessionPhase::of($session, TimeService::fromStorage('2026-01-05 01:30:00')));
        $this->assertSame(SessionPhase::OPEN, SessionPhase::of($session, TimeService::fromStorage('2026-01-05 03:59:59')));
        $this->assertSame(SessionPhase::GRACE, SessionPhase::of($session, TimeService::fromStorage('2026-01-05 04:00:00')));
        $this->assertSame(SessionPhase::GRACE, SessionPhase::of($session, TimeService::fromStorage('2026-01-05 04:15:00')));
        $this->assertSame(SessionPhase::CLOSED, SessionPhase::of($session, TimeService::fromStorage('2026-01-05 04:15:01')));
    }

    public function testCancelledSessionIsAlwaysClosed(): void
    {
        $session = [
            'status'       => 'cancelled',
            'start_at'     => '2026-01-05 02:00:00',
            'end_at'       => '2026-01-05 04:00:00',
            'grace_end_at' => '2026-01-05 04:15:00',
        ];

        $this->assertSame(SessionPhase::CLOSED, SessionPhase::of($session, TimeService::fromStorage('2026-01-05 01:00:00')));
    }

    // -----------------------------------------------------------------------
    // BR-07: token QR
    // -----------------------------------------------------------------------

    public function testQrTokenRotatesEveryFiveSeconds(): void
    {
        $secret = str_repeat('k', 32);
        $t      = 1_700_000_000;

        $this->assertSame(intdiv($t, 5), QrTokenService::bucket($t));
        $this->assertNotSame(
            QrTokenService::tokenFor($secret, 7, QrTokenService::bucket($t)),
            QrTokenService::tokenFor($secret, 7, QrTokenService::bucket($t + 5))
        );
    }

    public function testQrTokenIsTwelveHexCharacters(): void
    {
        $token = QrTokenService::tokenFor(str_repeat('k', 32), 1, 1000);

        $this->assertSame(12, strlen($token));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{12}$/', $token);
    }

    public function testQrPayloadParsesAndRejectsGarbage(): void
    {
        $payload = QrTokenService::payload(str_repeat('k', 32), 42, 1_700_000_000);

        $this->assertStringStartsWith('IHM1.42.', $payload);

        $parsed = QrTokenService::parse($payload);

        $this->assertSame(42, $parsed['session_id']);

        $this->assertNull(QrTokenService::parse('https://example.test/abc'));
        $this->assertNull(QrTokenService::parse('IHM1.42'));
        $this->assertNull(QrTokenService::parse('IHM1.abc.0123456789ab'));
        $this->assertNull(QrTokenService::parse('IHM1.42.nothex!!'));
    }

    /**
     * UAT-03 / FR-MNT-03: screenshot > 10 detik ditolak; scan detik 4,5 dengan
     * jeda 2 detik diterima.
     */
    public function testQrIsAcceptedForCurrentAndPreviousBucketOnly(): void
    {
        $secret = str_repeat('k', 32);
        $t      = 1_700_000_000;

        // Token pada detik 4 dari bucket berjalan.
        $atSecond4 = $t - ($t % 5) + 4;
        $token     = QrTokenService::tokenFor($secret, 5, QrTokenService::bucket($atSecond4));

        // Scan 2 detik kemudian (detik 6) -> bucket berikutnya, masih diterima.
        $this->assertTrue(QrTokenService::verify($secret, 5, $token, $atSecond4 + 2));

        // Screenshot 11 detik kemudian -> ditolak.
        $this->assertFalse(QrTokenService::verify($secret, 5, $token, $atSecond4 + 11));
    }

    public function testQrVerifyIsBoundToSessionId(): void
    {
        $secret = str_repeat('k', 32);
        $t      = 1_700_000_000;
        $token  = QrTokenService::tokenFor($secret, 5, QrTokenService::bucket($t));

        $this->assertFalse(QrTokenService::verify($secret, 6, $token, $t));
    }

    // -----------------------------------------------------------------------
    // FR-MNT-03 / 06: scan kehadiran
    // -----------------------------------------------------------------------

    public function testScanRecordsPresenceAndRepeatScanDoesNotDuplicate(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [$groupId, $mentor, $sessionId, $userId] = $this->scenario();

        $payload = $this->currentQrFor($sessionId);

        $service = new AttendanceService();

        $first = $service->scan(['id' => $userId, 'role' => 'user'], $payload);

        $this->assertTrue($first['ok']);
        $this->assertSame(AttendanceStatus::PRESENT, $first['attendance']['status']);

        $second = $service->scan(['id' => $userId, 'role' => 'user'], $payload);

        $this->assertTrue($second['ok']);

        $count = db_connect()->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->countAllResults();

        $this->assertSame(1, $count);
    }

    public function testScanBeforeSessionOpensIsRejected(): void
    {
        TimeService::freeze('2026-01-05 01:00:00');

        [, , $sessionId, $userId] = $this->scenario();

        $result = (new AttendanceService())->scan(['id' => $userId, 'role' => 'user'], $this->currentQrFor($sessionId));

        $this->assertFalse($result['ok']);
        $this->assertSame(409, $result['status']);
        $this->assertSame('SESSION_NOT_OPEN', $result['error']);
    }

    public function testScanAfterGraceEndIsRejected(): void
    {
        TimeService::freeze('2026-01-05 04:20:00');

        [, , $sessionId, $userId] = $this->scenario();

        $result = (new AttendanceService())->scan(['id' => $userId, 'role' => 'user'], $this->currentQrFor($sessionId));

        $this->assertFalse($result['ok']);
        $this->assertSame(409, $result['status']);
    }

    public function testExpiredQrIsRejected(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [, , $sessionId, $userId] = $this->scenario();

        $service = new AttendanceService();
        $qr      = $this->currentQrFor($sessionId);

        // Maju 20 detik: bucket token sudah lewat jauh.
        TimeService::freeze('2026-01-05 02:30:20');

        $result = $service->scan(['id' => $userId, 'role' => 'user'], $qr);

        $this->assertFalse($result['ok']);
        $this->assertSame('INVALID_QR', $result['error']);
    }

    /**
     * UAT-04 / FR-MNT-06: dua akun scan dari satu ponsel -> keduanya tercatat
     * dan bertanda kuning.
     */
    public function testSharedDeviceFlagsBothRowsWithoutBlocking(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [$groupId, $mentor, $sessionId, $userA] = $this->scenario();

        $userB = $this->makeUser('peserta_b');
        $this->addMembership($userB['id'], $groupId, '2026-01-01');

        $device = hash('sha256', 'device-1');

        $service = new AttendanceService();

        $a = $service->scan(['id' => $userA, 'role' => 'user'], $this->currentQrFor($sessionId), $device);
        $b = $service->scan(['id' => $userB['id'], 'role' => 'user'], $this->currentQrFor($sessionId), $device);

        $this->assertTrue($a['ok']);
        $this->assertTrue($b['ok']);

        $rows = db_connect()->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->get()
            ->getResultArray();

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $this->assertSame(1, (int) $row['is_flagged']);
        }
    }

    public function testSharedDeviceFlagCanBeDisabledBySetting(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [$groupId, $mentor, $sessionId, $userA] = $this->scenario();

        db_connect()->table('app_settings')->insert([
            'key'            => 'enable_device_flag',
            'value'          => '0',
            'effective_from' => '2026-01-01 00:00:00',
            'created_at'     => '2026-01-01 00:00:00',
            'updated_at'     => '2026-01-01 00:00:00',
        ]);

        $userB = $this->makeUser('peserta_b');
        $this->addMembership($userB['id'], $groupId, '2026-01-01');

        $device  = hash('sha256', 'device-1');
        $service = new AttendanceService();

        $service->scan(['id' => $userA, 'role' => 'user'], $this->currentQrFor($sessionId), $device);
        $service->scan(['id' => $userB['id'], 'role' => 'user'], $this->currentQrFor($sessionId), $device);

        $flagged = db_connect()->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->where('is_flagged', 1)
            ->countAllResults();

        $this->assertSame(0, $flagged);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-04: izin / sakit
    // -----------------------------------------------------------------------

    public function testExcuseRequiresReason(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [, , $sessionId, $userId] = $this->scenario();

        $result = (new AttendanceService())->setOwnReason(['id' => $userId, 'role' => 'user'], $sessionId, 'izin', '   ');

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertArrayHasKey('reason', $result['fields']);
    }

    public function testExcuseIsRejectedAfterSessionCloses(): void
    {
        TimeService::freeze('2026-01-05 04:30:00');

        [, , $sessionId, $userId] = $this->scenario();

        $result = (new AttendanceService())->setOwnReason(['id' => $userId, 'role' => 'user'], $sessionId, 'sakit', 'Demam');

        $this->assertFalse($result['ok']);
        $this->assertSame(409, $result['status']);
    }

    public function testExcuseIsAcceptedBeforeSessionOpens(): void
    {
        TimeService::freeze('2026-01-05 01:00:00');

        [, , $sessionId, $userId] = $this->scenario();

        $result = (new AttendanceService())->setOwnReason(['id' => $userId, 'role' => 'user'], $sessionId, 'izin', 'Acara keluarga');

        $this->assertTrue($result['ok']);
        $this->assertSame(AttendanceStatus::EXCUSED, $result['attendance']['status']);
    }

    public function testExcuseCanBeSwappedBetweenSickAndExcused(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [, , $sessionId, $userId] = $this->scenario();

        $service = new AttendanceService();

        $service->setOwnReason(['id' => $userId, 'role' => 'user'], $sessionId, 'izin', 'Acara keluarga');
        $second = $service->setOwnReason(['id' => $userId, 'role' => 'user'], $sessionId, 'sakit', 'Demam');

        $this->assertTrue($second['ok']);
        $this->assertSame(AttendanceStatus::SICK, $second['attendance']['status']);
    }

    public function testParticipantCannotChangeStatusAfterPresent(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [, , $sessionId, $userId] = $this->scenario();

        $service = new AttendanceService();
        $service->scan(['id' => $userId, 'role' => 'user'], $this->currentQrFor($sessionId));

        $result = $service->setOwnReason(['id' => $userId, 'role' => 'user'], $sessionId, 'izin', 'Mendadak');

        $this->assertFalse($result['ok']);
        $this->assertSame(409, $result['status']);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-05: finalisasi otomatis
    // -----------------------------------------------------------------------

    /**
     * UAT-05: lewat +15 menit menjadi Alpa; cron dua kali tidak menggandakan.
     */
    public function testFinalizationMarksAbsentAndIsIdempotent(): void
    {
        TimeService::freeze('2026-01-05 04:20:00');

        [$groupId, $mentor, $sessionId, $userId] = $this->scenario();

        $service = new AttendanceService();

        $first = $service->finalizeDueSessions();

        $this->assertSame(1, $first['sessions']);
        $this->assertSame(1, $first['created']);

        $attendance = db_connect()->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        $this->assertSame(AttendanceStatus::ABSENT, $attendance['status']);
        $this->assertSame('Tidak mengisi hingga sesi ditutup', $attendance['reason']);

        $second = $service->finalizeDueSessions();

        $this->assertSame(0, $second['sessions']);

        $count = db_connect()->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->countAllResults();

        $this->assertSame(1, $count);
    }

    /**
     * UAT-11 / FR-MNT-10: sesi libur (cancelled) tidak menghasilkan Alpa.
     */
    public function testCancelledSessionProducesNoAbsence(): void
    {
        TimeService::freeze('2026-01-05 04:20:00');

        [$groupId, $mentor, $sessionId, $userId] = $this->scenario();

        (new SessionService())->cancel($mentor, $sessionId, 'Libur nasional');

        $result = (new AttendanceService())->finalizeDueSessions();

        $this->assertSame(0, $result['sessions']);

        $count = db_connect()->table('mentoring_attendances')->where('session_id', $sessionId)->countAllResults();

        $this->assertSame(0, $count);
    }

    public function testFinalizationDoesNotOverwriteExistingAttendance(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [$groupId, $mentor, $sessionId, $userId] = $this->scenario();

        $service = new AttendanceService();
        $service->scan(['id' => $userId, 'role' => 'user'], $this->currentQrFor($sessionId));

        TimeService::freeze('2026-01-05 04:20:00');
        $service->finalizeDueSessions();

        $row = db_connect()->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        $this->assertSame(AttendanceStatus::PRESENT, $row['status']);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-07: koreksi manual + log
    // -----------------------------------------------------------------------

    public function testMentorCorrectionRequiresReasonAndIsLogged(): void
    {
        TimeService::freeze('2026-01-05 04:20:00');

        [$groupId, $mentor, $sessionId, $userId] = $this->scenario();

        $service = new AttendanceService();
        $service->finalizeDueSessions();

        $attendance = db_connect()->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        // Alasan kosong ditolak.
        $rejected = $service->mentorSet($mentor, $sessionId, $userId, 'izin', '');

        $this->assertFalse($rejected['ok']);
        $this->assertSame(422, $rejected['status']);

        // Koreksi ke Izin tercatat di log.
        $corrected = $service->mentorSet($mentor, $sessionId, $userId, 'izin', 'Peserta mengirim surat izin');

        $this->assertTrue($corrected['ok']);
        $this->assertSame(AttendanceStatus::EXCUSED, $corrected['attendance']['status']);

        $logs = $service->logsForAttendance($mentor, (int) $attendance['id']);

        $this->assertTrue($logs['ok']);
        $this->assertNotEmpty($logs['logs']);

        $last = $logs['logs'][count($logs['logs']) - 1];

        $this->assertSame(AttendanceStatus::ABSENT, $last['old_status']);
        $this->assertSame(AttendanceStatus::EXCUSED, $last['new_status']);
        $this->assertSame('Peserta mengirim surat izin', $last['note']);
        $this->assertSame((int) $mentor['id'], $last['actor_id']);
    }

    public function testMentorCannotCorrectSessionOutsideScope(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [$groupId, $mentor, $sessionId, $userId] = $this->scenario();

        $otherMentor = $this->makeUser('mentor_lain', 'admin');

        $result = (new AttendanceService())->mentorSet($otherMentor, $sessionId, $userId, 'izin', 'Coba');

        $this->assertFalse($result['ok']);
        $this->assertSame(404, $result['status']);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-11: headcount
    // -----------------------------------------------------------------------

    public function testHeadcountIsStored(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');

        [$groupId, $mentor, $sessionId] = $this->scenario();

        $result = (new AttendanceService())->setHeadcount($mentor, $sessionId, 27);

        $this->assertTrue($result['ok']);
        $this->assertSame(27, $result['session']['headcount']);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-12 / BR-13: perlu disapa
    // -----------------------------------------------------------------------

    public function testTwoConsecutiveAbsencesMarkParticipantForGreeting(): void
    {
        [$groupId, $mentor, $sessionId, $userId] = $this->scenario();

        $this->addMembership($userId, $groupId, '2026-01-01');

        // Dua sesi closed sebelumnya, keduanya Alpa.
        foreach (['2025-12-22', '2025-12-29'] as $date) {
            $s = $this->makeSession($groupId, [
                'start_at'     => $date . ' 02:00:00',
                'end_at'       => $date . ' 04:00:00',
                'grace_end_at' => $date . ' 04:15:00',
                'status'       => 'closed',
                'finalized_at' => $date . ' 04:20:00',
            ]);

            db_connect()->table('mentoring_attendances')->insert([
                'session_id'        => $s['id'],
                'user_id'           => $userId,
                'group_id_snapshot' => $groupId,
                'status'            => AttendanceStatus::ABSENT,
                'reason'            => 'Tidak mengisi hingga sesi ditutup',
                'recorded_by'       => null,
                'recorded_at'       => $date . ' 04:20:00',
                'is_late'           => 0,
                'device_hash'       => null,
                'is_flagged'        => 0,
                'created_at'        => $date . ' 04:20:00',
                'updated_at'        => $date . ' 04:20:00',
            ]);
        }

        $result = (new AttendanceReportService())->needsGreeting($mentor, $groupId);

        $this->assertTrue($result['ok']);
        $this->assertContains($userId, $result['user_ids']);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-14 / BR-17: ganti hari mentoring
    // -----------------------------------------------------------------------

    public function testChangingMentoringWeekdayCreatesTransitionCycle(): void
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1); // Senin
        $this->makeUser('mentor', 'admin');

        $cycles = new CycleService();

        // Siklus berjalan: 2026-01-06 .. 2026-01-12 (Senin).
        $current = $cycles->ensureCycleEndingAt($groupId, '2026-01-12');

        $result = $cycles->changeMentoringWeekday($groupId, 3, '2026-01-08'); // ganti ke Rabu

        $this->assertTrue($result['changed']);
        $this->assertGreaterThanOrEqual(1, $result['cycles_created']);

        $group = db_connect()->table('groups')->where('id', $groupId)->get()->getRowArray();

        $this->assertSame(3, (int) $group['mentoring_weekday']);

        // Siklus berjalan tetap utuh.
        $still = db_connect()->table('cycles')->where('id', $current['id'])->get()->getRowArray();

        $this->assertSame('2026-01-12', $still['end_date']);
    }

    public function testCyclesDoNotOverlapAfterWeekdayChange(): void
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);

        $cycles = new CycleService();

        $cycles->ensureCycleEndingAt($groupId, '2026-01-12');
        $cycles->changeMentoringWeekday($groupId, 3, '2026-01-08');

        $rows = db_connect()->table('cycles')->where('group_id', $groupId)->orderBy('start_date', 'ASC')->get()->getResultArray();

        $previousEnd = null;

        foreach ($rows as $row) {
            if ($previousEnd !== null) {
                $this->assertGreaterThan($previousEnd, $row['start_date'], 'Siklus tidak boleh tumpang tindih.');
            }

            $previousEnd = $row['end_date'];
        }
    }

    // -----------------------------------------------------------------------
    // SEC-08: qr_secret tidak pernah ikut ke payload (dan bukan UTF-8 valid)
    // -----------------------------------------------------------------------

    public function testSessionPayloadNeverIncludesQrSecret(): void
    {
        $groupId = $this->makeGroup();
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $service = new SessionService();

        $created = $service->create($mentor, [
            'group_id'     => $groupId,
            'title'        => 'Kajian',
            'planned_date' => '2026-01-07',
            'start_at'     => '2026-01-07 08:00',
            'end_at'       => '2026-01-07 10:00',
        ]);

        $this->assertTrue($created['ok']);
        $this->assertArrayNotHasKey('qr_secret', $created['session']);

        // Payload harus bisa di-encode ke JSON (qr_secret VARBINARY bukan UTF-8).
        $this->assertNotFalse(json_encode($created['session']));

        $sessionId = (int) $created['session']['id'];

        $updated = $service->update($mentor, $sessionId, ['title' => 'Kajian 2']);

        $this->assertTrue($updated['ok']);
        $this->assertArrayNotHasKey('qr_secret', $updated['session']);
        $this->assertNotFalse(json_encode($updated['session']));

        $cancelled = $service->cancel($mentor, $sessionId, 'Libur');

        $this->assertTrue($cancelled['ok']);
        $this->assertArrayNotHasKey('qr_secret', $cancelled['session']);
        $this->assertNotFalse(json_encode($cancelled['session']));
    }

    // -----------------------------------------------------------------------
    // SEC-02: peserta hanya melihat sesi kelompoknya
    // -----------------------------------------------------------------------

    public function testParticipantOnlySeesSessionsOfTheirOwnGroup(): void
    {
        [$groupId, $mentor, $sessionId, $userId] = $this->scenario();

        $otherGroup   = $this->makeGroup('Kelompok B', 'Asia/Jakarta', 1);
        $otherSession = $this->makeSession($otherGroup);

        $service = new SessionService();

        $this->assertNotNull($service->findForParticipant($userId, $sessionId));
        $this->assertNull($service->findForParticipant($userId, (int) $otherSession['id']));

        $list = $service->listForParticipant($userId);
        $ids  = array_map(static fn (array $r): int => (int) $r['id'], $list);

        $this->assertContains($sessionId, $ids);
        $this->assertNotContains((int) $otherSession['id'], $ids);
    }

    // -----------------------------------------------------------------------
    // BR-10 / BR-11: laporan kehadiran
    // -----------------------------------------------------------------------

    public function testAttendancePercentageIsPresentOverClosedSessions(): void
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $user = $this->makeUser('peserta');
        $this->addMembership($user['id'], $groupId, '2026-01-01');

        // Dua sesi closed di Januari 2026: hadir 1, izin 1 -> 50%.
        $s1 = $this->makeSession($groupId, [
            'start_at' => '2026-01-05 02:00:00', 'end_at' => '2026-01-05 04:00:00',
            'grace_end_at' => '2026-01-05 04:15:00', 'status' => 'closed',
            'finalized_at' => '2026-01-05 04:20:00',
        ]);
        $s2 = $this->makeSession($groupId, [
            'start_at' => '2026-01-12 02:00:00', 'end_at' => '2026-01-12 04:00:00',
            'grace_end_at' => '2026-01-12 04:15:00', 'status' => 'closed',
            'finalized_at' => '2026-01-12 04:20:00',
        ]);

        $this->insertAttendance($s1['id'], $user['id'], $groupId, AttendanceStatus::PRESENT);
        $this->insertAttendance($s2['id'], $user['id'], $groupId, AttendanceStatus::EXCUSED);

        $result = (new AttendanceReportService())->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');

        $this->assertTrue($result['ok']);

        $row = $result['report']['rows'][0];

        $this->assertSame(1, $row['hadir']);
        $this->assertSame(1, $row['izin']);
        $this->assertSame(50.0, $row['percentage']);
    }

    /**
     * BR-10: tanpa sesi -> "—" bukan 0%.
     */
    public function testNoSessionsYieldsDashNotZeroPercent(): void
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $user = $this->makeUser('peserta');
        $this->addMembership($user['id'], $groupId, '2026-01-01');

        $result = (new AttendanceReportService())->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');

        $this->assertTrue($result['ok']);

        $row = $result['report']['rows'][0];

        $this->assertNull($row['percentage']);
        $this->assertSame('—', $row['percentage_label']);
    }

    /**
     * UAT-09 / SEC-02: pembina kelompok lain -> 404.
     */
    public function testReportForAnotherGroupIsNotFound(): void
    {
        $groupId  = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor   = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $otherGroup = $this->makeGroup('Kelompok B', 'Asia/Jakarta', 1);

        $result = (new AttendanceReportService())->build($mentor, $otherGroup, 'monthly', '2026-01-01', '2026-01-31');

        $this->assertFalse($result['ok']);
        $this->assertSame(404, $result['status']);
    }

    public function testReportIsSementaraWhileCycleIsStillRunning(): void
    {
        TimeService::freeze('2026-02-01 00:00:00');

        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $cycles = new CycleService();
        $cycles->ensureCycleEndingAt($groupId, '2026-03-02');

        $result = (new AttendanceReportService())->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');

        $this->assertTrue($result['ok']);
        $this->assertSame('Sementara', $result['report']['status_label']);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-07 / FR-MNT-12: pemateri, notulensi, selisih headcount
    // -----------------------------------------------------------------------

    public function testSpeakerAndNotesCanBeSetOnCreateAndUpdate(): void
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $service = new SessionService();

        $created = $service->create($mentor, [
            'group_id'     => $groupId,
            'title'        => 'Kajian',
            'planned_date' => '2026-01-07',
            'start_at'     => '2026-01-07 08:00',
            'end_at'       => '2026-01-07 10:00',
            'speaker'      => 'Ustadz Ahmad',
            'notes'        => 'Membahas adab menuntut ilmu.',
        ]);

        $this->assertTrue($created['ok']);
        $this->assertSame('Ustadz Ahmad', $created['session']['speaker']);
        $this->assertSame('Membahas adab menuntut ilmu.', $created['session']['notes']);

        $updated = $service->update($mentor, (int) $created['session']['id'], [
            'speaker' => 'Ustadzah Aminah',
            'notes'   => 'Notulensi diperbarui.',
        ]);

        $this->assertTrue($updated['ok']);
        $this->assertSame('Ustadzah Aminah', $updated['session']['speaker']);
        $this->assertSame('Notulensi diperbarui.', $updated['session']['notes']);
    }

    public function testReportIncludesHeadcountDifferenceAndUnconfirmedLabel(): void
    {
        [$groupId, $mentor, $sessionId, $userId] = $this->makeReportFixture();

        (new AttendanceService())->setHeadcount($mentor, $sessionId, 3);

        $result = (new AttendanceReportService())->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');

        $this->assertTrue($result['ok']);

        $sessionRow = $result['report']['session_rows'][0];

        $this->assertSame(3, $sessionRow['headcount']);
        $this->assertSame(1, $sessionRow['hadir_count']);
        $this->assertSame(2, $sessionRow['difference']);
        $this->assertSame('2', $sessionRow['headcount_label']);

        // Headcount belum diisi -> label khusus, bukan 0.
        db_connect()->table('mentoring_sessions')->where('id', $sessionId)->update(['headcount' => null]);

        $unconfirmed = (new AttendanceReportService())->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');

        $this->assertSame('Jumlah belum dikonfirmasi', $unconfirmed['report']['session_rows'][0]['headcount_label']);
    }

    // -----------------------------------------------------------------------
    // FR-RPT-02 / FR-RPT-03: ekspor Excel dan PDF
    // -----------------------------------------------------------------------

    public function testExcelExportHasThreeSheetsAndNoAdminName(): void
    {
        [$groupId, $mentor, $sessionId, $userId] = $this->makeReportFixture('Peserta Satu');

        $mentor['name'] = 'Pembina Rahasia';
        db_connect()->table('users')->where('id', $mentor['id'])->update(['name' => 'Pembina Rahasia']);

        db_connect()->table('mentoring_sessions')->where('id', $sessionId)->update([
            'speaker'   => 'Ustadz Ahmad',
            'notes'     => 'Notulensi sesi pertama.',
            'headcount' => 2,
        ]);

        $result = (new ReportExportService())->export($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31', 'xlsx');

        $this->assertTrue($result['ok']);
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $result['content_type']
        );
        $this->assertStringEndsWith('.xlsx', $result['filename']);
        // ZIP ("PK\x03\x04") berisi workbook dengan tiga lembar.
        $this->assertStringStartsWith("PK\x03\x04", $result['binary']);
        $this->assertStringContainsString('Rekap Kehadiran', $result['binary']);
        $this->assertStringContainsString('Absensi', $result['binary']);
        $this->assertStringContainsString('Notulensi', $result['binary']);
        $this->assertStringContainsString('Peserta Satu', $result['binary']);
        $this->assertStringContainsString('Ustadz Ahmad', $result['binary']);
        // FR-RPT-02: nama admin tidak masuk tabel peserta.
        $this->assertStringNotContainsString('Pembina Rahasia', $result['binary']);
    }

    public function testPdfExportIsValidPdf(): void
    {
        [$groupId, $mentor] = $this->makeReportFixture();

        $result = (new ReportExportService())->export($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31', 'pdf');

        $this->assertTrue($result['ok']);
        $this->assertSame('application/pdf', $result['content_type']);
        $this->assertStringEndsWith('.pdf', $result['filename']);
        $this->assertStringStartsWith('%PDF-', $result['binary']);
    }

    /**
     * FR-RPT-03: unduhan tercatat; kelompok lain 404; format salah 422.
     */
    public function testExportIsLoggedAndScoped(): void
    {
        [$groupId, $mentor] = $this->makeReportFixture();

        $ok = (new ReportExportService())->export($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31', 'xlsx');

        $this->assertTrue($ok['ok']);

        $audit = db_connect()->table('audit_logs')
            ->where('action', 'export_generated')
            ->where('object_type', 'attendance_report')
            ->where('object_id', (string) $groupId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($audit);

        $otherGroup = $this->makeGroup('Kelompok B', 'Asia/Jakarta', 1);
        $denied     = (new ReportExportService())->export($mentor, $otherGroup, 'monthly', '2026-01-01', '2026-01-31', 'xlsx');

        $this->assertFalse($denied['ok']);
        $this->assertSame(404, $denied['status']);

        $invalid = (new ReportExportService())->export($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31', 'csv');

        $this->assertFalse($invalid['ok']);
        $this->assertSame(422, $invalid['status']);
    }

    /**
     * Satu kelompok, satu pembina, satu peserta, satu sesi closed dengan hadir.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: int, 3: int}
     */
    private function makeReportFixture(string $participantName = 'Peserta'): array
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $user = $this->makeUser('peserta', 'user', ['name' => $participantName]);
        $this->addMembership($user['id'], $groupId, '2026-01-01');

        $session = $this->makeSession($groupId, [
            'title'         => 'Kajian Pertama',
            'start_at'      => '2026-01-05 02:00:00',
            'end_at'        => '2026-01-05 04:00:00',
            'grace_end_at'  => '2026-01-05 04:15:00',
            'status'        => 'closed',
            'finalized_at'  => '2026-01-05 04:20:00',
        ]);

        $this->insertAttendance((int) $session['id'], (int) $user['id'], $groupId, AttendanceStatus::PRESENT);

        return [$groupId, $mentor, (int) $session['id'], (int) $user['id']];
    }

    // -----------------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------------

    /**
     * Satu kelompok, satu pembina, satu peserta, satu sesi pada 2026-01-05
     * pukul 02:00-04:00 UTC (09:00-11:00 WIB).
     *
     * @return array{0: int, 1: array<string, mixed>, 2: int, 3: int}
     */
    private function scenario(): array
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);

        $user = $this->makeUser('peserta');
        $this->addMembership($user['id'], $groupId, '2026-01-01');

        $session = $this->makeSession($groupId);

        return [$groupId, $mentor, (int) $session['id'], (int) $user['id']];
    }

    private function currentQrFor(int $sessionId): string
    {
        $session = db_connect()->table('mentoring_sessions')->where('id', $sessionId)->get()->getRowArray();

        return QrTokenService::payload((string) $session['qr_secret'], $sessionId);
    }

    private function insertAttendance(int $sessionId, int $userId, int $groupId, string $status): void
    {
        $stamp = TimeService::toStorage(TimeService::now());

        db_connect()->table('mentoring_attendances')->insert([
            'session_id'        => $sessionId,
            'user_id'           => $userId,
            'group_id_snapshot' => $groupId,
            'status'            => $status,
            'reason'            => null,
            'recorded_by'       => $userId,
            'recorded_at'       => $stamp,
            'is_late'           => 0,
            'device_hash'       => null,
            'is_flagged'        => 0,
            'created_at'        => $stamp,
            'updated_at'        => $stamp,
        ]);
    }
}
