<?php

namespace Tests\Unit;

use App\Filters\PrivacyConsentFilter;
use App\Libraries\AttendanceStatus;
use App\Libraries\AuditLogger;
use App\Libraries\TimeService;
use App\Libraries\TokenService;
use App\Libraries\XlsxReader;
use App\Libraries\XlsxWriter;
use App\Services\AttendanceReportService;
use App\Services\AuthService;
use App\Services\ConsentService;
use App\Services\UserService;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use Config\App;
use Tests\Support\Fase1TestCase;

/**
 * Audit Fase 1-4: perlindungan akun, P0 endpoint pengguna, privasi berversi,
 * laporan kehadiran beku, idempotensi tilawah, impor XLSX.
 *
 * @internal
 */
final class FaseAuditFixTest extends Fase1TestCase
{
    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function profile(array $user): array
    {
        $row = db_connect()->table('users')->where('id', (int) $user['id'])->get()->getRowArray();
        $this->assertNotNull($row);

        return $row;
    }

    private function activePrivacyRows(int $userId): int
    {
        return db_connect()->table('consents')
            ->where('user_id', $userId)
            ->where('type', 'privacy')
            ->where('revoked_at IS NULL', null, false)
            ->countAllResults();
    }

    private function makeRequest(string $path, ?array $user = null, string $method = 'POST'): IncomingRequest
    {
        $request = new IncomingRequest(new App(), new URI('http://example.com/' . ltrim($path, '/')), null, new UserAgent());
        $request = $request->withMethod($method);

        if ($user !== null) {
            $request->user = $user;
        }

        return $request;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function addSession(int $groupId, array $overrides): array
    {
        return $this->makeSession($groupId, $overrides);
    }

    private function insertAttendance(int $sessionId, int $userId, int $groupId, string $status): void
    {
        $now = TimeService::toStorage(TimeService::now());

        db_connect()->table('mentoring_attendances')->insert([
            'session_id'       => $sessionId,
            'user_id'          => $userId,
            'group_id_snapshot' => $groupId,
            'status'           => $status,
            'reason'           => null,
            'recorded_by'      => null,
            'recorded_at'      => $now,
            'is_late'          => 0,
            'device_hash'      => null,
            'is_flagged'       => 0,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
    }

    /**
     * ZIP minimal untuk menguji pembacaan XLSX terkompresi (deflate).
     *
     * @param array<string, string> $entries name => isi mentah
     */
    private function zipDeflated(array $entries): string
    {
        $local  = '';
        $central = '';
        $offset = 0;

        foreach ($entries as $name => $data) {
            $compressed = gzdeflate($data);
            $crc        = crc32($data);
            $size       = strlen($data);
            $compSize   = strlen($compressed);
            $nameLen    = strlen($name);

            $local .= "PK\x03\x04"
                . pack('vvvvvVVVvv', 20, 0, 8, 0, 0, $crc, $compSize, $size, $nameLen, 0)
                . $name . $compressed;

            $central .= "PK\x01\x02"
                . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, 8, 0, 0, $crc, $compSize, $size, $nameLen, 0, 0, 0, 0, 0, $offset)
                . $name;

            $offset += 30 + $nameLen + $compSize;
        }

        $count = count($entries);

        return $local . $central
            . "PK\x05\x06"
            . pack('vvvvVVv', 0, 0, $count, $count, strlen($central), strlen($local), 0);
    }

    // -----------------------------------------------------------------------
    // FR-AUTH-02: penghitung percobaan login
    // -----------------------------------------------------------------------

    public function testClearFailuresOnlyRemovesTheCanonicalUsername(): void
    {
        TimeService::freeze('2027-01-01 08:00:00');
        $this->makeUser('budi');
        $this->makeUser('siti');
        $service = new AuthService();

        $service->login('budi', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');
        $service->login('siti', 'wrong-password', TokenService::CLIENT_WEB, '10.0.0.1');
        $result = $service->login('budi', 'password123', TokenService::CLIENT_WEB, '10.0.0.1');
        $this->assertTrue($result['ok']);

        $db = db_connect();
        $this->assertSame(0, $db->table('login_attempts')->where('username', 'budi')->countAllResults());
        // IP yang sama (NAT) tidak ikut direset untuk akun lain.
        $this->assertSame(1, $db->table('login_attempts')->where('username', 'siti')->countAllResults());
        $this->assertSame(1, $db->table('login_attempts')->where('ip', '10.0.0.1')->countAllResults());
    }

    // -----------------------------------------------------------------------
    // FR-AUTH-08: perlindungan akun pengelola & diri sendiri
    // -----------------------------------------------------------------------

    public function testNobodyCanDeactivateTheirOwnAccount(): void
    {
        $super = $this->makeUser('super', 'super_admin');
        $this->makeUser('super2', 'super_admin');
        $result = (new UserService())->deactivate($super, (int) $super['id']);

        $this->assertFalse($result['ok']);
        $this->assertSame('FORBIDDEN', $result['error']);
        $this->assertSame(403, $result['status']);
        $this->assertNull($this->profile($super)['deactivated_at']);
    }

    public function testAdminCannotDeactivateAnotherManagerAccount(): void
    {
        $mentor = $this->makeUser('pembina', 'admin');
        $admin  = $this->makeUser('pembina2', 'admin');
        $result = (new UserService())->deactivate($mentor, (int) $admin['id']);

        $this->assertFalse($result['ok']);
        $this->assertSame('FORBIDDEN', $result['error']);
        $this->assertSame(403, $result['status']);
        $this->assertNull($this->profile($admin)['deactivated_at']);
    }

    public function testTheLastActiveSuperAdminCannotBeDeactivated(): void
    {
        TimeService::freeze('2027-01-20 03:00:00');
        $super = $this->makeUser('super', 'super_admin');
        $other = $this->makeUser('super2', 'super_admin');
        $service = new UserService();
        $this->assertTrue($service->deactivate($super, (int) $other['id'])['ok']);

        // Hanya satu super admin aktif: menonaktifkannya ditolak.
        $result = $service->deactivate($other, (int) $super['id']);

        $this->assertFalse($result['ok']);
        $this->assertSame('LAST_SUPER_ADMIN', $result['error']);
        $this->assertSame(409, $result['status']);
        $this->assertNull($this->profile($super)['deactivated_at']);
    }

    public function testTheLastSuperAdminCannotBeDemoted(): void
    {
        $super  = $this->makeUser('super', 'super_admin');
        $second = $this->makeUser('super2', 'super_admin');
        $service = new UserService();

        // Masih ada super admin lain: demosi boleh.
        $this->assertTrue($service->changeRole($super, (int) $second['id'], 'admin')['ok']);
        $this->assertSame('admin', $this->profile($second)['role']);

        // Hanya satu super admin aktif tersisa: demosi ditolak agar
        // instalasi tidak terkunci (FR-AUTH-08).
        $third = $this->makeUser('super3', 'super_admin');
        $this->assertTrue($service->changeRole($super, (int) $third['id'], 'admin')['ok']);
        $this->assertSame('admin', $this->profile($third)['role']);

        // super adalah satu-satunya super_admin aktif: upaya lain mendemokan
        // super ditolak (tidak ada pelaku super lain yang bisa melakukannya,
        // jadi uji lewat akun super admin kedua yang baru dibuat lalu
        // dinonaktifkan).
        $fourth = $this->makeUser('super4', 'super_admin');
        db_connect()->table('users')->where('id', (int) $fourth['id'])
            ->update(['deactivated_at' => TimeService::toStorage(TimeService::now())]);
        $result = $service->changeRole($fourth, (int) $super['id'], 'admin');
        $this->assertFalse($result['ok']);
        $this->assertSame('LAST_SUPER_ADMIN', $result['error']);
        $this->assertSame(409, $result['status']);
        $this->assertSame('super_admin', $this->profile($super)['role']);
    }

    public function testNobodyCanChangeTheirOwnRole(): void
    {
        $super = $this->makeUser('super', 'super_admin');
        $this->makeUser('super2', 'super_admin');
        $result = (new UserService())->changeRole($super, (int) $super['id'], 'admin');

        $this->assertFalse($result['ok']);
        $this->assertSame('FORBIDDEN', $result['error']);
        $this->assertSame(403, $result['status']);
        $this->assertSame('super_admin', $this->profile($super)['role']);
    }

    public function testRoleChangeRevokesLiveTokens(): void
    {
        $super  = $this->makeUser('super', 'super_admin');
        $target = $this->makeUser('budi');
        $tokens = new TokenService();
        $issued = $tokens->issue((int) $target['id'], TokenService::CLIENT_WEB);

        $this->assertTrue((new UserService())->changeRole($super, (int) $target['id'], 'admin')['ok']);

        $this->assertNull($tokens->resolve($issued['token']));
    }

    public function testDeactivationAuditsClosedMemberships(): void
    {
        TimeService::freeze('2027-01-20 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $user    = $this->makeUser('budi');
        $this->addMembership((int) $user['id'], $groupId, '2027-01-05');

        $this->assertTrue((new UserService())->deactivate($super, (int) $user['id'])['ok']);

        $log = db_connect()->table('audit_logs')
            ->where('action', AuditLogger::MEMBERSHIP_CLOSED)
            ->where('object_type', 'group_membership')
            ->get()
            ->getRowArray();

        $this->assertNotNull($log);
        $metadata = json_decode((string) $log['metadata'], true);
        $this->assertSame('2027-01-19', $metadata['left_date']);
        $this->assertSame('deactivated', $metadata['reason']);
    }

    // -----------------------------------------------------------------------
    // FR-AUTH-08 / BR-20: pencabutan persetujuan privasi & aktivasi ulang
    // -----------------------------------------------------------------------

    public function testRevokingPrivacyRevokesAllLiveTokensAndDeactivates(): void
    {
        TimeService::freeze('2027-01-10 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $this->publishPrivacyNotice('1.0');
        $user = $this->makeUser('budi', 'user', ['pending_group_id' => $groupId]);

        $consents = new ConsentService();
        $this->assertTrue($consents->grant((int) $user['id'], 'privacy')['ok']);
        $tokens = new TokenService();
        $web    = $tokens->issue((int) $user['id'], TokenService::CLIENT_WEB);
        $mobile = $tokens->issue((int) $user['id'], TokenService::CLIENT_MOBILE);
        // Data lama: dua baris hidup sekaligus.
        db_connect()->table('consents')->insert([
            'user_id'    => (int) $user['id'],
            'type'       => 'privacy',
            'version'    => '1.0',
            'granted_at' => TimeService::toStorage(TimeService::now()),
            'revoked_at' => null,
            'created_at' => TimeService::toStorage(TimeService::now()),
            'updated_at' => TimeService::toStorage(TimeService::now()),
        ]);

        $this->assertTrue($consents->revoke((int) $user['id'], 'privacy')['ok']);

        $this->assertSame(0, $this->activePrivacyRows((int) $user['id']));
        $this->assertNotNull($this->profile($user)['deactivated_at']);
        $this->assertNull($tokens->resolve($web['token']));
        $this->assertNull($tokens->resolve($mobile['token']));
        // Token dicabut di database, bukan hanya karena akun nonaktif.
        $revoked = db_connect()->table('auth_tokens')
            ->where('user_id', (int) $user['id'])
            ->where('revoked_at IS NULL', null, false)
            ->countAllResults();
        $this->assertSame(0, $revoked);
        // Token baru pun tidak bisa dipakai selama akun nonaktif.
        $fresh = $tokens->issue((int) $user['id'], TokenService::CLIENT_WEB);
        $this->assertNull($tokens->resolve($fresh['token']));

        // Keanggotaan yang baru dimulai hari ini dibatalkan (left < joined):
        // baris dihapus dan peserta kembali menunggu di kelompok asal (BR-20).
        $membership = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->get()
            ->getRowArray();
        $this->assertNull($membership);
        $this->assertSame($groupId, (int) $this->profile($user)['pending_group_id']);
    }

    public function testReactivateResetsConsentAndRestoresPendingGroup(): void
    {
        TimeService::freeze('2027-01-10 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $user    = $this->makeUser('budi', 'user', ['pending_group_id' => $groupId]);
        $consents = new ConsentService();
        $this->publishPrivacyNotice('1.0');
        $this->assertTrue($consents->grant((int) $user['id'], 'privacy')['ok']);

        $service = new UserService();
        $this->assertTrue($service->deactivate($super, (int) $user['id'])['ok']);

        $result = $service->reactivate($super, (int) $user['id']);

        $this->assertTrue($result['ok']);
        $profile = $this->profile($user);
        $this->assertNull($profile['deactivated_at']);
        $this->assertSame($groupId, (int) $profile['pending_group_id']);
        // BR-20: persetujuan lama dicabut; pengguna harus menyetujui ulang.
        $this->assertSame(0, $this->activePrivacyRows((int) $user['id']));
        $this->assertFalse($consents->isGranted((int) $user['id'], 'privacy'));

        // Peserta tidak memegang keanggotaan aktif sampai setuju ulang.
        $active = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->where('left_date IS NULL', null, false)
            ->countAllResults();
        $this->assertSame(0, $active);

        // Persetujuan ulang membuat keanggotaan baru (joined = tanggal setuju).
        $this->assertTrue($consents->grant((int) $user['id'], 'privacy')['ok']);
        $membership = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->where('left_date IS NULL', null, false)
            ->get()
            ->getRowArray();
        $this->assertNotNull($membership);
        $this->assertSame($groupId, (int) $membership['group_id']);
        $this->assertSame('2027-01-10', $membership['joined_date']);

        $log = db_connect()->table('audit_logs')->where('action', AuditLogger::USER_REACTIVATED)->get()->getRowArray();
        $this->assertNotNull($log);
    }

    public function testReactivateRequiresADeactivatedAccount(): void
    {
        $super  = $this->makeUser('super', 'super_admin');
        $target = $this->makeUser('budi');
        $result = (new UserService())->reactivate($super, (int) $target['id']);

        $this->assertFalse($result['ok']);
        $this->assertSame('NOT_DEACTIVATED', $result['error']);
        $this->assertSame(409, $result['status']);
    }

    public function testReactivateIsScopedToTheMentorsGroups(): void
    {
        $own   = $this->makeGroup('Kelompok Binaan');
        $other = $this->makeGroup('Kelompok Lain');
        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($own, (int) $mentor['id']);
        $target = $this->makeUser('budi', 'user', [
            'pending_group_id' => $other,
            'deactivated_at'   => TimeService::toStorage(TimeService::now()),
        ]);

        $result = (new UserService())->reactivate($mentor, (int) $target['id']);

        $this->assertFalse($result['ok']);
        $this->assertSame('NOT_FOUND', $result['error']);
        $this->assertSame(404, $result['status']);
    }

    // -----------------------------------------------------------------------
    // FR-PRV-01 / BR-20: pemberitahuan privasi berversi
    // -----------------------------------------------------------------------

    public function testPublishingAPrivacyNoticeIsSuperAdminOnlyAndUnique(): void
    {
        $mentor = $this->makeUser('pembina', 'admin');
        $super  = $this->makeUser('super', 'super_admin');
        $service = new ConsentService();

        $forbidden = $service->publishPrivacyNotice($mentor, [
            'version' => '2.0', 'body' => 'Isi', 'is_material' => true,
        ]);
        $this->assertFalse($forbidden['ok']);
        $this->assertSame(403, $forbidden['status']);

        $created = $service->publishPrivacyNotice($super, [
            'version' => '2.0', 'body' => 'Isi baru', 'is_material' => true,
        ]);
        $this->assertTrue($created['ok']);
        $this->assertTrue($created['notice']['is_material'] === 1);

        $duplicate = $service->publishPrivacyNotice($super, [
            'version' => '2.0', 'body' => 'Isi lain', 'is_material' => false,
        ]);
        $this->assertFalse($duplicate['ok']);
        $this->assertSame(422, $duplicate['status']);
        $this->assertArrayHasKey('version', $duplicate['fields']);

        $invalid = $service->publishPrivacyNotice($super, [
            'version' => '3.0', 'body' => '', 'is_material' => 'maybe',
        ]);
        $this->assertFalse($invalid['ok']);
        $this->assertArrayHasKey('body', $invalid['fields']);
        $this->assertArrayHasKey('is_material', $invalid['fields']);

        $log = db_connect()->table('audit_logs')
            ->where('action', AuditLogger::PRIVACY_NOTICE_PUBLISHED)
            ->countAllResults();
        $this->assertSame(1, $log);
    }

    public function testMaterialNoticeMakesAnEarlierConsentStaleUntilReconsent(): void
    {
        TimeService::freeze('2027-01-05 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $this->publishPrivacyNotice('1.0');
        $user = $this->makeUser('budi', 'user', ['pending_group_id' => $groupId]);
        $consents = new ConsentService();
        $this->assertTrue($consents->grant((int) $user['id'], 'privacy')['ok']);

        TimeService::freeze('2027-01-08 03:00:00');
        $this->assertTrue($consents->publishPrivacyNotice($super, [
            'version' => '2.0', 'body' => 'Perubahan material', 'is_material' => true,
        ])['ok']);

        $this->assertFalse($consents->isGranted((int) $user['id'], 'privacy'));
        $this->assertFalse($consents->privacyConsentIsCurrent($consents->active((int) $user['id'], 'privacy')));

        $regrant = $consents->grant((int) $user['id'], 'privacy');
        $this->assertTrue($regrant['ok']);
        $this->assertSame('2.0', $regrant['consent']['version']);
        $this->assertTrue($consents->isGranted((int) $user['id'], 'privacy'));

        $rows = db_connect()->table('consents')
            ->where('user_id', (int) $user['id'])
            ->where('type', 'privacy')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows[0]['revoked_at']);
        $this->assertNull($rows[1]['revoked_at']);

        $log = db_connect()->table('audit_logs')
            ->where('action', AuditLogger::CONSENT_GRANTED)
            ->where('object_type', 'consent')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
        $metadata = json_decode((string) $log['metadata'], true);
        $this->assertSame('1.0', $metadata['superseded_version']);

        // Mengulang persetujuan versi yang sama tetap idempoten.
        $this->assertTrue($consents->grant((int) $user['id'], 'privacy')['ok']);
        $this->assertSame(2, db_connect()->table('consents')
            ->where('user_id', (int) $user['id'])->where('type', 'privacy')->countAllResults());
    }

    public function testPrivacyConsentFilterBlocksOnlyStaleWrites(): void
    {
        TimeService::freeze('2027-01-05 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $this->publishPrivacyNotice('1.0');
        $user = $this->makeUser('budi', 'user', ['pending_group_id' => $groupId]);
        $consents = new ConsentService();
        $this->assertTrue($consents->grant((int) $user['id'], 'privacy')['ok']);
        $fresh = $this->profile($user);

        $filter = new PrivacyConsentFilter();
        $this->assertNull($filter->before($this->makeRequest('api/v1/me/prayer-preference', $fresh)));

        TimeService::freeze('2027-01-08 03:00:00');
        $this->assertTrue($consents->publishPrivacyNotice($super, [
            'version' => '2.0', 'body' => 'Perubahan material', 'is_material' => true,
        ])['ok']);

        // Baca tetap boleh; tulis data pribadi ditahan sampai setuju ulang.
        $this->assertNull($filter->before($this->makeRequest('api/v1/bookmarks', $fresh, 'GET')));
        $blocked = $filter->before($this->makeRequest('api/v1/me/prayer-preference', $fresh));

        $this->assertInstanceOf(Response::class, $blocked);
        $this->assertSame(403, $blocked->getStatusCode());
        $this->assertStringContainsString('PRIVACY_CONSENT_REQUIRED', (string) $blocked->getBody());

        // Akun yang belum pernah setuju tidak ditahan filter (aturan
        // keanggotaan yang menanganinya).
        $waiting = $this->profile($this->makeUser('siti', 'user', ['pending_group_id' => $groupId]));
        $this->assertNull($filter->before($this->makeRequest('api/v1/me/prayer-preference', $waiting)));

        $this->assertTrue($consents->grant((int) $user['id'], 'privacy')['ok']);
        $this->assertNull($filter->before($this->makeRequest('api/v1/me/prayer-preference', $fresh)));
    }

    // -----------------------------------------------------------------------
    // BR-19: persetujuan khusus peserta perempuan
    // -----------------------------------------------------------------------

    public function testHalanganAndExactPercentageAreRejectedForMaleParticipants(): void
    {
        $male   = $this->makeUser('budi', 'user', ['gender' => 'L']);
        $female = $this->makeUser('siti', 'user', ['gender' => 'P']);
        $service = new ConsentService();

        foreach (['halangan', 'exact_percentage'] as $type) {
            $result = $service->grant((int) $male['id'], $type);
            $this->assertFalse($result['ok']);
            $this->assertSame('NOT_APPLICABLE', $result['error']);
            $this->assertSame(422, $result['status']);
            $this->assertSame(0, db_connect()->table('consents')
                ->where('user_id', (int) $male['id'])->where('type', $type)->countAllResults());

            $ok = $service->grant((int) $female['id'], $type);
            $this->assertTrue($ok['ok']);
        }
    }

    // -----------------------------------------------------------------------
    // FR-AUTH-05: PATCH /admin/users/{id}
    // -----------------------------------------------------------------------

    public function testUpdateParticipantChangesAllowedFieldsOnly(): void
    {
        TimeService::freeze('2027-01-05 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $other   = $this->makeGroup('Kelompok B');
        $mentor  = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);
        $this->assignMentor($other, (int) $mentor['id']);
        $target = $this->makeUser('budi', 'user', [
            'pending_group_id'  => $groupId,
            'planned_join_date' => '2027-01-10',
            'gender'            => 'L',
        ]);
        $service = new UserService();

        $result = $service->updateParticipant($mentor, (int) $target['id'], [
            'name'              => 'Budi Santoso',
            'gender'            => 'P',
            'group_id'          => $other,
            'planned_join_date' => '2027-01-12',
        ]);
        $this->assertTrue($result['ok']);
        $profile = $this->profile($target);
        $this->assertSame('Budi Santoso', $profile['name']);
        $this->assertSame('P', $profile['gender']);
        $this->assertSame($other, (int) $profile['pending_group_id']);
        $this->assertSame('2027-01-12', $profile['planned_join_date']);

        // SEC-03: field di luar daftar putih ditolak.
        foreach (['role', 'password_hash', 'must_change_password', 'deactivated_at'] as $field) {
            $rejected = $service->updateParticipant($mentor, (int) $target['id'], [$field => 'admin']);
            $this->assertFalse($rejected['ok'], $field);
            $this->assertSame(422, $rejected['status'], $field);
            $this->assertArrayHasKey($field, $rejected['fields'], $field);
        }

        $empty = $service->updateParticipant($mentor, (int) $target['id'], []);
        $this->assertFalse($empty['ok']);
        $this->assertSame(422, $empty['status']);

        $newer = db_connect()->table('audit_logs')
            ->where('action', AuditLogger::USER_UPDATED)
            ->where('object_type', 'user')
            ->get()
            ->getRowArray();
        $this->assertNotNull($newer);
    }

    public function testUpdateParticipantRefusesMovingAnActiveMember(): void
    {
        $groupId = $this->makeGroup('Kelompok A');
        $other   = $this->makeGroup('Kelompok B');
        $mentor  = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);
        $this->assignMentor($other, (int) $mentor['id']);
        $target = $this->makeUser('budi');
        $this->addMembership((int) $target['id'], $groupId, '2027-01-01');
        $service = new UserService();

        $result = $service->updateParticipant($mentor, (int) $target['id'], ['group_id' => $other]);

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertArrayHasKey('group_id', $result['fields']);
    }

    public function testUpdateParticipantIsForbiddenForManagerAccountsAndOutOfScopeIs404(): void
    {
        $own   = $this->makeGroup('Kelompok Binaan');
        $other = $this->makeGroup('Kelompok Lain');
        $super = $this->makeUser('super', 'super_admin');
        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($own, (int) $mentor['id']);
        $outsider = $this->makeUser('andi', 'user', ['pending_group_id' => $other]);
        $service = new UserService();

        $forbidden = $service->updateParticipant($super, (int) $mentor['id'], ['name' => 'Baru']);
        $this->assertFalse($forbidden['ok']);
        $this->assertSame(403, $forbidden['status']);

        $missing = $service->updateParticipant($mentor, (int) $outsider['id'], ['name' => 'Baru']);
        $this->assertFalse($missing['ok']);
        $this->assertSame('NOT_FOUND', $missing['error']);
        $this->assertSame(404, $missing['status']);
    }

    // -----------------------------------------------------------------------
    // BR-02 / BR-15 / BR-14: keanggotaan
    // -----------------------------------------------------------------------

    public function testMentorOpensAMembershipForAConsentedParticipant(): void
    {
        TimeService::freeze('2027-01-10 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $mentor  = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);
        $this->publishPrivacyNotice('1.0');
        // Peserta yang persetujuannya sudah tercatat sebelum kelompoknya
        // ditetapkan: persetujuan tanpa pending_group_id tidak membuat
        // keanggotaan, sehingga pembina perlu membukanya lewat endpoint ini.
        $user = $this->makeUser('budi', 'user');
        $this->assertTrue((new ConsentService())->grant((int) $user['id'], 'privacy')['ok']);
        db_connect()->table('users')->where('id', (int) $user['id'])
            ->update(['pending_group_id' => $groupId]);

        $result = (new UserService())->openMembership($mentor, (int) $user['id'], [
            'group_id'    => $groupId,
            'joined_date' => '2027-01-10',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame($groupId, (int) $result['membership']['group_id']);
        $this->assertSame('2027-01-10', $result['membership']['joined_date']);
        $this->assertNull($result['membership']['left_date']);

        $log = db_connect()->table('audit_logs')->where('action', AuditLogger::MEMBERSHIP_OPENED)->get()->getRowArray();
        $this->assertNotNull($log);
    }

    public function testOpeningRequiresACurrentPrivacyConsentAndNoOverlap(): void
    {
        TimeService::freeze('2027-01-10 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $user    = $this->makeUser('budi');
        $service = new UserService();

        $noConsent = $service->openMembership($super, (int) $user['id'], [
            'group_id'    => $groupId,
            'joined_date' => '2027-01-10',
        ]);
        $this->assertFalse($noConsent['ok']);
        $this->assertSame('PRIVACY_CONSENT_REQUIRED', $noConsent['error']);
        $this->assertSame(422, $noConsent['status']);

        $this->publishPrivacyNotice('1.0');
        $this->assertTrue((new ConsentService())->grant((int) $user['id'], 'privacy')['ok']);

        // joined_date sebelum tanggal persetujuan ditolak (BR-14).
        $early = $service->openMembership($super, (int) $user['id'], [
            'group_id'    => $groupId,
            'joined_date' => '2027-01-05',
        ]);
        $this->assertFalse($early['ok']);
        $this->assertSame(422, $early['status']);
        $this->assertArrayHasKey('joined_date', $early['fields']);

        $this->assertTrue($service->openMembership($super, (int) $user['id'], [
            'group_id'    => $groupId,
            'joined_date' => '2027-01-10',
        ])['ok']);

        $overlap = $service->openMembership($super, (int) $user['id'], [
            'group_id'    => $groupId,
            'joined_date' => '2027-01-12',
        ]);
        $this->assertFalse($overlap['ok']);
        $this->assertSame('MEMBERSHIP_OVERLAP', $overlap['error']);
        $this->assertSame(422, $overlap['status']);
    }

    public function testTransferIsSuperAdminOnlyAndClosesTheOldMembership(): void
    {
        TimeService::freeze('2027-01-05 03:00:00');
        $groupA = $this->makeGroup('Kelompok A');
        $groupB = $this->makeGroup('Kelompok B');
        $super  = $this->makeUser('super', 'super_admin');
        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($groupA, (int) $mentor['id']);
        $this->assignMentor($groupB, (int) $mentor['id']);
        $this->publishPrivacyNotice('1.0');
        $user = $this->makeUser('budi', 'user');
        $this->assertTrue((new ConsentService())->grant((int) $user['id'], 'privacy')['ok']);
        // Kelompok ditetapkan setelah persetujuan: belum ada keanggotaan.
        db_connect()->table('users')->where('id', (int) $user['id'])
            ->update(['pending_group_id' => $groupA]);
        $service = new UserService();

        TimeService::freeze('2027-01-10 03:00:00');
        $this->assertTrue($service->openMembership($super, (int) $user['id'], [
            'group_id'    => $groupA,
            'joined_date' => '2027-01-10',
        ])['ok']);

        TimeService::freeze('2027-01-20 03:00:00');
        $denied = $service->openMembership($mentor, (int) $user['id'], [
            'group_id'    => $groupB,
            'joined_date' => '2027-01-20',
        ]);
        $this->assertFalse($denied['ok']);
        $this->assertSame(403, $denied['status']);

        $moved = $service->openMembership($super, (int) $user['id'], [
            'group_id'    => $groupB,
            'joined_date' => '2027-01-20',
        ]);
        $this->assertTrue($moved['ok']);

        $rows = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(2, $rows);
        $this->assertSame($groupA, (int) $rows[0]['group_id']);
        $this->assertSame('2027-01-19', $rows[0]['left_date']);
        $this->assertSame($groupB, (int) $rows[1]['group_id']);
        $this->assertNull($rows[1]['left_date']);
    }

    public function testOpeningOnAClosedSessionDateIsLockedByBr15(): void
    {
        TimeService::freeze('2027-01-10 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $this->publishPrivacyNotice('1.0');
        $user = $this->makeUser('budi');
        $this->assertTrue((new ConsentService())->grant((int) $user['id'], 'privacy')['ok']);

        // Sesi ditutup pada 2027-01-15: keanggotaan baru tidak boleh dimulai
        // pada tanggal sesi closed (BR-15).
        TimeService::freeze('2027-01-20 03:00:00');
        $this->addSession($groupId, [
            'start_at' => '2027-01-15 02:00:00', 'end_at' => '2027-01-15 04:00:00',
            'grace_end_at' => '2027-01-15 04:15:00', 'status' => 'closed',
            'finalized_at' => '2027-01-15 04:20:00',
        ]);

        $result = (new UserService())->openMembership($super, (int) $user['id'], [
            'group_id'    => $groupId,
            'joined_date' => '2027-01-15',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame('MEMBERSHIP_LOCKED', $result['error']);
        $this->assertSame(422, $result['status']);
    }

    public function testClosingAMembershipDefaultsToThePreviousDay(): void
    {
        TimeService::freeze('2027-01-20 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $user    = $this->makeUser('budi');
        $this->addMembership((int) $user['id'], $groupId, '2027-01-05');
        $service = new UserService();

        $result = $service->closeMembership($super, (int) $user['id'], []);

        $this->assertTrue($result['ok']);
        $this->assertSame('2027-01-19', $result['membership']['left_date']);
        $log = db_connect()->table('audit_logs')
            ->where('action', AuditLogger::MEMBERSHIP_CLOSED)
            ->get()
            ->getRowArray();
        $this->assertNotNull($log);
    }

    public function testClosingBeforeJoiningCancelsTheMembership(): void
    {
        TimeService::freeze('2027-01-10 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $user    = $this->makeUser('budi');
        $membershipId = $this->addMembership((int) $user['id'], $groupId, '2027-01-15');

        $result = (new UserService())->closeMembership($super, (int) $user['id'], ['left_date' => '2027-01-12']);

        // left_date sebelum joined_date: keanggotaan dibatalkan (baris dihapus).
        $this->assertTrue($result['ok']);
        $this->assertSame(0, db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])->countAllResults());
        $this->assertTrue($result['membership']['cancelled']);
    }

    // -----------------------------------------------------------------------
    // FR-AUTH-01: impor XLSX atomik
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function importMentor(): array
    {
        $group  = $this->makeGroup('Kelompok A');
        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($group, (int) $mentor['id']);

        return ['group_id' => $group, 'mentor' => $mentor];
    }

    public function testImportCreatesAllParticipantsOrNone(): void
    {
        TimeService::freeze('2027-01-05 03:00:00');
        ['group_id' => $groupId, 'mentor' => $mentor] = $this->importMentor();
        $service = new UserService();

        $rows = [
            ['Nama', 'Username', 'Jenis Kelamin', 'Kelompok', 'Rencana Bergabung'],
            ['Budi Santoso', 'budi', 'L', 'Kelompok A', '2027-01-10'],
            ['Siti Aminah', 'siti', 'p', (string) $groupId, ''],
        ];
        $result = (new UserService())->importParticipants($mentor, $rows);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['count']);
        $this->assertGreaterThanOrEqual(12, strlen($result['created'][0]['temporary_password']));
        $this->assertSame(2, db_connect()->table('users')->where('role', 'user')->countAllResults());
        $budi = db_connect()->table('users')->where('username', 'budi')->get()->getRowArray();
        $this->assertSame($groupId, (int) $budi['pending_group_id']);
        $this->assertSame('2027-01-10', $budi['planned_join_date']);
        $this->assertSame(1, (int) $budi['must_change_password']);
        $siti = db_connect()->table('users')->where('username', 'siti')->get()->getRowArray();
        $this->assertSame('P', $siti['gender']);
        $this->assertNull($siti['planned_join_date']);
        $this->assertSame('Budi Santoso', $budi['name']);

        // Kunci audit impor.
        $log = db_connect()->table('audit_logs')->where('action', AuditLogger::USER_CREATED)->get()->getResultArray();
        $this->assertCount(2, $log);
        $this->assertSame('import', json_decode((string) $log[0]['metadata'], true)['source']);

        // Atomik: satu baris salah membatalkan semuanya.
        $before = db_connect()->table('users')->countAllResults();
        $broken = $service->importParticipants($mentor, [
            ['nama', 'username', 'gender', 'kelompok'],
            ['Andi', 'andi', 'L', 'Kelompok A'],
            ['Budi Ganda', 'BUDI', 'L', 'Kelompok A'],
            ['Citra', 'citra', 'X', 'Kelompok Lain'],
        ]);
        $this->assertFalse($broken['ok']);
        $this->assertSame(422, $broken['status']);
        $this->assertArrayHasKey('rows.3.username', $broken['fields']);
        $this->assertArrayHasKey('rows.4.gender', $broken['fields']);
        $this->assertArrayHasKey('rows.4.group', $broken['fields']);
        $this->assertSame($before, db_connect()->table('users')->countAllResults());
    }

    public function testImportNeutralisesFormulaText(): void
    {
        ['mentor' => $mentor] = $this->importMentor();
        $rows = [
            ['nama', 'username', 'gender', 'kelompok'],
            ['=HYPERLINK("http://contoh")', 'andi', 'L', 'Kelompok A'],
            ["+62812345", 'citra', 'P', 'Kelompok A'],
            ['@dinda', 'dinda', 'P', 'Kelompok A'],
        ];

        $result = (new UserService())->importParticipants($mentor, $rows);
        $this->assertTrue($result['ok']);
        $names = db_connect()->table('users')->where('role', 'user')->orderBy('username', 'ASC')
            ->get()->getResultArray();
        $byUsername = [];
        foreach ($names as $row) {
            $byUsername[$row['username']] = $row['name'];
        }
        $this->assertSame("'=HYPERLINK(\"http://contoh\")", $byUsername['andi']);
        $this->assertSame("'+62812345", $byUsername['citra']);
        $this->assertSame("'@dinda", $byUsername['dinda']);
    }

    public function testImportRejectsHeadersOutsideTheSchema(): void
    {
        ['mentor' => $mentor] = $this->importMentor();
        $result = (new UserService())->importParticipants($mentor, [
            ['nama', 'username', 'gender'],
            ['Andi', 'andi', 'L'],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertArrayHasKey('file', $result['fields']);
    }

    public function testImportIsScopedToTheMentorsGroups(): void
    {
        $other  = $this->makeGroup('Kelompok Lain');
        $mentor = $this->makeUser('pembina', 'admin');
        $this->assignMentor($this->makeGroup('Kelompok Binaan'), (int) $mentor['id']);

        $result = (new UserService())->importParticipants($mentor, [
            ['nama', 'username', 'gender', 'kelompok'],
            ['Andi', 'andi', 'L', (string) $other],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertArrayHasKey('rows.2.group', $result['fields']);
        $this->assertSame(0, db_connect()->table('users')->where('role', 'user')->countAllResults());
    }

    // -----------------------------------------------------------------------
    // SEC-07: pembaca XLSX minimal
    // -----------------------------------------------------------------------

    public function testXlsxReaderReadsWhatXlsxWriterWrites(): void
    {
        $binary = (new XlsxWriter())->addSheet('Peserta', [
            ['Nama', 'Username', 'Jenis Kelamin', 'Kelompok'],
            ['Budi Santoso', 'budi', 'L', 'Kelompok A'],
            ['=SUM(1,2)', 'siti', 'P', 'Kelompok A'],
        ])->toString();

        $rows = XlsxReader::readRows($binary);

        $this->assertSame(['Nama', 'Username', 'Jenis Kelamin', 'Kelompok'], $rows[0]);
        $this->assertSame(['Budi Santoso', 'budi', 'L', 'Kelompok A'], $rows[1]);
        // SEC-07: teks berawalan rumus dinetralkan saat dibaca, idempoten.
        $this->assertSame("'=SUM(1,2)", $rows[2][0]);
        $this->assertSame("'=SUM(1,2)", XlsxReader::neutraliseFormula($rows[2][0]));
        $this->assertSame("'=1+1", XlsxReader::neutraliseFormula('=1+1'));
        $this->assertSame("'+62", XlsxReader::neutraliseFormula('+62'));
    }

    public function testXlsxReaderHandlesDeflatedEntriesAndSharedStrings(): void
    {
        $sheet = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
            . '<row r="2"><c r="A2" t="inlineStr"><is><t>Budi</t></is></c><c r="C2"><v>42</v></c></row>'
            . '</sheetData></worksheet>';
        $shared = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<si><t>Nama</t></si><si><t>Usia</t></si></sst>';
        $binary = $this->zipDeflated([
            'xl/worksheets/sheet1.xml' => $sheet,
            'xl/sharedStrings.xml'     => $shared,
        ]);

        $rows = XlsxReader::readRows($binary);

        $this->assertSame(['Nama', 'Usia'], $rows[0]);
        $this->assertSame('Budi', $rows[1][0]);
        $this->assertSame('', $rows[1][1]);
        $this->assertSame('42', $rows[1][2]);
    }

    public function testXlsxReaderRejectsNonXlsxAndOversizedEntries(): void
    {
        $threw = false;
        try {
            XlsxReader::readRows('bukan zip');
        } catch (\RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw);

        $zip = $this->zipDeflated([
            'xl/worksheets/sheet1.xml' => str_repeat('x', 5 * 1024 * 1024 + 1),
        ]);
        $big = false;
        try {
            XlsxReader::readRows($zip);
        } catch (\RuntimeException) {
            $big = true;
        }
        $this->assertTrue($big);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-06 / BR-18: penanda perangkat mengikuti pengaturan bertanggal
    // -----------------------------------------------------------------------

    public function testDeviceFlagFollowsTheEffectiveDatedSetting(): void
    {
        TimeService::freeze('2026-01-05 02:30:00');
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, $mentor['id']);
        $session = $this->makeSession($groupId, [
            'start_at' => '2026-01-05 02:00:00', 'end_at' => '2026-01-05 04:00:00',
            'grace_end_at' => '2026-01-05 04:15:00',
        ]);
        $sessionId = (int) $session['id'];
        $userA = $this->makeUser('peserta_a');
        $userB = $this->makeUser('peserta_b');
        $this->addMembership((int) $userA['id'], $groupId, '2026-01-01');
        $this->addMembership((int) $userB['id'], $groupId, '2026-01-01');

        $now = TimeService::toStorage(TimeService::now());
        // Baris pertama (1) diabaikan karena yang berlaku pada tanggal sesi
        // adalah baris dengan effective_from terbaru yang tidak melewatinya.
        db_connect()->table('app_settings')->insert([
            'key' => 'enable_device_flag', 'value' => '1', 'effective_from' => '2026-01-01',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        db_connect()->table('app_settings')->insert([
            'key' => 'enable_device_flag', 'value' => '0', 'effective_from' => '2026-01-05',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        // Masa depan: belum berlaku pada 2026-01-05.
        db_connect()->table('app_settings')->insert([
            'key' => 'enable_device_flag', 'value' => '1', 'effective_from' => '2026-02-01',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $service  = new \App\Services\AttendanceService();
        $device   = hash('sha256', 'device-1');
        $qr       = \App\Libraries\QrTokenService::payload((string) $session['qr_secret'], $sessionId);

        $a = $service->scan(['id' => $userA['id'], 'role' => 'user'], $qr, $device);
        $b = $service->scan(['id' => $userB['id'], 'role' => 'user'], $qr, $device);

        $this->assertTrue($a['ok']);
        $this->assertTrue($b['ok']);

        $rows = db_connect()->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->get()
            ->getResultArray();
        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $this->assertSame(0, (int) $row['is_flagged']);
        }
    }

    // -----------------------------------------------------------------------
    // FR-YMY-09 / BR-21: idempotensi tilawah & hari terisi
    // -----------------------------------------------------------------------

    public function testTilawahKeyOfASoftDeletedEntryIsAConflict(): void
    {
        TimeService::freeze('2027-01-06 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $user = $this->makeUser('budi');
        $this->addMembership((int) $user['id'], $groupId, '2027-01-01');
        (new \App\Libraries\CycleService())->ensureCycleForDate($groupId, '2027-01-06');
        $now = TimeService::toStorage(TimeService::now());
        db_connect()->table('app_settings')->insert([
            'key' => 'mushaf_total_pages', 'value' => '20', 'effective_from' => '2027-01-01',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $service = new \App\Services\YaumiyahLogService();
        $first = $service->addTilawah($user, [
            'log_date' => '2027-01-06', 'pages' => 5, 'idempotency_key' => 'k-1',
        ]);
        $this->assertTrue($first['ok']);
        $this->assertTrue($service->deleteTilawah($user, (int) $first['data']['id'])['ok']);

        $again = $service->addTilawah($user, [
            'log_date' => '2027-01-06', 'pages' => 5, 'idempotency_key' => 'k-1',
        ]);

        $this->assertFalse($again['ok']);
        $this->assertFalse($again['replay'] ?? false);
        $this->assertSame(409, $again['status']);
        $this->assertSame('IDEMPOTENCY_CONFLICT', $again['error']);
        $this->assertSame(1, db_connect()->table('tilawah_entries')->where('user_id', (int) $user['id'])->countAllResults());
    }

    public function testZeroPageTilawahDoesNotCountAsAFilledDay(): void
    {
        TimeService::freeze('2027-01-06 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $user = $this->makeUser('budi');
        $this->addMembership((int) $user['id'], $groupId, '2027-01-01');
        (new \App\Libraries\CycleService())->ensureCycleForDate($groupId, '2027-01-06');
        $now = TimeService::toStorage(TimeService::now());
        db_connect()->table('app_settings')->insert([
            'key' => 'mushaf_total_pages', 'value' => '20', 'effective_from' => '2027-01-01',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $service = new \App\Services\YaumiyahLogService();
        $result  = $service->addTilawah($user, [
            'log_date' => '2027-01-06', 'pages' => 0, 'idempotency_key' => 'zero',
        ]);
        $this->assertTrue($result['ok']);

        $calc = new \App\Services\YaumiyahCalculator();
        $cycle = (new \App\Libraries\CycleService())->ensureCycleForDate($groupId, '2027-01-06');
        $computed = $calc->compute((int) $user['id'], $groupId, (string) $cycle['start_date'], (string) $cycle['end_date']);

        $this->assertSame(0, $computed['filled_days']);
    }

    // -----------------------------------------------------------------------
    // FR-MNT-13 / BR-11 / BR-18: laporan kehadiran beku
    // -----------------------------------------------------------------------

    /**
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function reportFixture(): array
    {
        $groupId = $this->makeGroup('Kelompok A', 'Asia/Jakarta', 1);
        $mentor  = $this->makeUser('mentor', 'admin');
        $this->assignMentor($groupId, (int) $mentor['id']);
        $user = $this->makeUser('peserta');
        $this->addMembership((int) $user['id'], $groupId, '2026-01-01');
        $s1 = $this->makeSession($groupId, [
            'start_at' => '2026-01-05 02:00:00', 'end_at' => '2026-01-05 04:00:00',
            'grace_end_at' => '2026-01-05 04:15:00', 'status' => 'closed',
            'finalized_at' => '2026-01-05 04:20:00',
        ]);
        // Siklus Januari sudah berakhir (+1 hari 23.59 lewat) -> laporan Final.
        $cycles = new \App\Libraries\CycleService();
        $cycles->ensureCycleForDate($groupId, '2026-01-05', '2026-01-04 00:00:00');
        $cycles->ensureCycleForDate($groupId, '2026-01-31', '2026-01-31 00:00:00');

        return [$groupId, $mentor, ['user' => $user, 'session' => $s1]];
    }

    public function testFinalAttendanceReportIsFrozenAndCorrectedAfterADataFix(): void
    {
        TimeService::freeze('2026-02-10 03:00:00');
        [$groupId, $mentor, $fixture] = $this->reportFixture();
        $user    = $fixture['user'];
        $session = $fixture['session'];
        $this->insertAttendance((int) $session['id'], (int) $user['id'], $groupId, AttendanceStatus::PRESENT);

        $service  = new AttendanceReportService();
        $first    = $service->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');
        $this->assertTrue($first['ok']);
        $this->assertSame('Final', $first['report']['status_label']);
        $this->assertSame(1, $first['report']['snapshot_version']);
        $this->assertSame(1, db_connect()->table('report_snapshots')->where('user_id IS NULL', null, false)->countAllResults());

        // Idempoten: data sumber sama -> snapshot yang sama, tanpa versi baru.
        $second = $service->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');
        $this->assertSame(1, $second['report']['snapshot_version']);
        $this->assertSame('Final', $second['report']['status_label']);
        $this->assertSame(1, db_connect()->table('report_snapshots')->where('user_id IS NULL', null, false)->countAllResults());

        // Koreksi sesudah Final -> versi baru "Final (dikoreksi)".
        db_connect()->table('mentoring_attendances')
            ->where('session_id', (int) $session['id'])
            ->where('user_id', (int) $user['id'])
            ->update(['status' => AttendanceStatus::EXCUSED]);

        $third = $service->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');
        $this->assertSame('Final (dikoreksi)', $third['report']['status_label']);
        $this->assertSame(2, $third['report']['snapshot_version']);
        $this->assertSame(0, $third['report']['rows'][0]['hadir']);
        $this->assertSame(1, $third['report']['rows'][0]['izin']);
        $this->assertSame(2, db_connect()->table('report_snapshots')->where('user_id IS NULL', null, false)->countAllResults());
        $this->assertSame(2, db_connect()->table('audit_logs')
            ->where('action', AuditLogger::REPORT_SNAPSHOT_CREATED)
            ->countAllResults());
    }

    public function testAttendanceReportKeepsDeactivatedParticipantsForSessionsTheyAttended(): void
    {
        TimeService::freeze('2026-02-10 03:00:00');
        [$groupId, $mentor, $fixture] = $this->reportFixture();
        $user    = $fixture['user'];
        $session = $fixture['session'];
        $this->insertAttendance((int) $session['id'], (int) $user['id'], $groupId, AttendanceStatus::PRESENT);
        // Dinonaktifkan pertengahan Januari: keanggotaan ditutup 15 Jan.
        db_connect()->table('users')->where('id', (int) $user['id'])
            ->update(['deactivated_at' => '2026-01-16 02:00:00']);
        db_connect()->table('group_memberships')->where('user_id', (int) $user['id'])
            ->update(['left_date' => '2026-01-15']);

        $result = (new AttendanceReportService())->build($mentor, $groupId, 'monthly', '2026-01-01', '2026-01-31');

        $this->assertTrue($result['ok']);
        $this->assertCount(1, $result['report']['rows']);
        $this->assertSame((int) $user['id'], $result['report']['rows'][0]['user_id']);
        $this->assertSame(1, $result['report']['rows'][0]['sesi_closed']);
        $this->assertSame(1, $result['report']['rows'][0]['hadir']);
        $this->assertSame(100.0, (float) $result['report']['rows'][0]['percentage']);
    }

    public function testDeactivationClosingDateUsesTheLatestClosedSession(): void
    {
        TimeService::freeze('2027-01-20 03:00:00');
        $groupId = $this->makeGroup('Kelompok A');
        $super   = $this->makeUser('super', 'super_admin');
        $user    = $this->makeUser('budi');
        $this->addMembership((int) $user['id'], $groupId, '2027-01-05');
        // Sesi closed hari ini (D): left_date = max(D-1, D) = D.
        $this->addSession($groupId, [
            'start_at' => '2027-01-20 02:00:00', 'end_at' => '2027-01-20 04:00:00',
            'grace_end_at' => '2027-01-20 04:15:00', 'status' => 'closed',
            'finalized_at' => '2027-01-20 04:20:00',
        ]);

        $this->assertTrue((new UserService())->deactivate($super, (int) $user['id'])['ok']);

        $membership = db_connect()->table('group_memberships')
            ->where('user_id', (int) $user['id'])
            ->get()
            ->getRowArray();
        $this->assertSame('2027-01-20', $membership['left_date']);
    }

    public function testFreezeDueFreezesFinalAttendanceReportsOnlyOnce(): void
    {
        TimeService::freeze('2026-02-10 03:00:00');
        [$groupId, $mentor, $fixture] = $this->reportFixture();
        $this->insertAttendance((int) $fixture['session']['id'], (int) $fixture['user']['id'], $groupId, AttendanceStatus::PRESENT);
        $service = new AttendanceReportService();

        $first  = $service->freezeDue();
        $second = $service->freezeDue();

        $this->assertGreaterThanOrEqual(1, $first['periods']);
        $this->assertGreaterThanOrEqual(1, $first['snapshots']);
        $this->assertSame(0, $second['snapshots']);
        $this->assertGreaterThanOrEqual(1, db_connect()->table('report_snapshots')->where('user_id IS NULL', null, false)->countAllResults());
    }
}
