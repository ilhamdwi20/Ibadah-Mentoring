<?php

namespace App\Services;

use App\Libraries\AttendanceStatus;
use App\Libraries\AuditLogger;
use App\Libraries\GroupScope;
use App\Libraries\QrTokenService;
use App\Libraries\SessionPhase;
use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Kehadiran sesi (FR-MNT-03..08, 11, 13; BR-09, BR-10, BR-13).
 *
 * Aturan pokok:
 *  - Peserta hanya bisa mengisi selama fase belum tertutup (BR-08).
 *  - Izin dan sakit wajib beralasan (FR-MNT-04).
 *  - Satu perangkat yang dipakai lebih dari satu akun pada sesi yang sama
 *    ditandai is_flagged = 1 tetapi tidak memblokir (FR-MNT-06).
 *  - Semua koreksi pembina tercatat di mentoring_attendance_logs (FR-MNT-07).
 */
final class AttendanceService
{
    private BaseConnection $db;
    private GroupScope $scope;
    private AuditLogger $audit;
    private SessionService $sessions;

    public function __construct(
        ?BaseConnection $db = null,
        ?GroupScope $scope = null,
        ?AuditLogger $audit = null,
        ?SessionService $sessions = null
    ) {
        $this->db       = $db ?? db_connect();
        $this->scope    = $scope ?? new GroupScope($this->db);
        $this->audit    = $audit ?? new AuditLogger($this->db);
        $this->sessions = $sessions ?? new SessionService($this->db, $this->scope, $this->audit);
    }

    /**
     * FR-MNT-03: scan QR untuk Hadir.
     *
     * Tanpa form tambahan. Scan ulang tidak menggandakan baris (unique index
     * session_id + user_id). QR hanya diterima pada fase terbuka/grace.
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, attendance?: array<string, mixed>, already_recorded?: bool}
     */
    public function scan(array $actor, string $payload, ?string $deviceHash = null): array
    {
        $parsed = QrTokenService::parse($payload);

        if ($parsed === null) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['qr' => ['Isi QR tidak dikenali.']],
            ];
        }

        $session = $this->sessions->find($parsed['session_id']);

        // SEC-02: sesi di luar cakupan atau tak ada -> 404.
        if ($session === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $userId = (int) $actor['id'];

        // Peserta hanya untuk sesi kelompoknya sendiri.
        if (! $this->isParticipantOfGroup($userId, (int) $session['group_id'], (string) $session['planned_date'])) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $phase = SessionPhase::of($session);

        if (! SessionPhase::acceptsScan($phase)) {
            return ['ok' => false, 'error' => 'SESSION_NOT_OPEN', 'status' => 409];
        }

        // BR-07: hanya bucket aktif dan bucket -1 yang diterima.
        if (! QrTokenService::verify($this->qrSecret($session), (int) $session['id'], $parsed['token'])) {
            return [
                'ok'     => false,
                'error'  => 'INVALID_QR',
                'status' => 422,
                'fields' => ['qr' => ['QR sudah kedaluwarsa. Pindai ulang.']],
            ];
        }

        $existing = $this->findAttendance((int) $session['id'], $userId);

        // Scan ulang tidak menggandakan; status hadir tetap dan hasil pertama
        // dikembalikan dengan already_recorded = true (PRD Bab 9).
        if ($existing !== null && $existing['status'] === AttendanceStatus::PRESENT) {
            return ['ok' => true, 'already_recorded' => true, 'attendance' => $this->present($existing)];
        }

        // Izin/sakit yang di-scan berubah menjadi hadir (BR-09).
        if ($existing !== null && ! in_array($existing['status'], AttendanceStatus::REASON_REQUIRED, true)) {
            return ['ok' => false, 'error' => 'ATTENDANCE_LOCKED', 'status' => 409];
        }

        $now   = TimeService::now();
        $stamp = TimeService::toStorage($now);

        $isLate = AttendanceStatus::isLate(AttendanceStatus::PRESENT, $now, $session);

        // Bab 9: perubahan kehadiran, log, penanda perangkat, dan audit log
        // berjalan dalam satu transaksi.
        $this->db->transBegin();

        try {
            if ($existing === null) {
                $this->db->table('mentoring_attendances')->insert([
                    'session_id'          => (int) $session['id'],
                    'user_id'             => $userId,
                    'group_id_snapshot'   => (int) $session['group_id'],
                    'status'              => AttendanceStatus::PRESENT,
                    'reason'              => null,
                    'recorded_by'         => $userId,
                    'recorded_at'         => $stamp,
                    'is_late'             => $isLate ? 1 : 0,
                    'device_hash'         => $deviceHash,
                    'is_flagged'          => 0,
                    'created_at'          => $stamp,
                    'updated_at'          => $stamp,
                ]);
            } else {
                $this->db->table('mentoring_attendances')
                    ->where('id', $existing['id'])
                    ->update([
                        'status'      => AttendanceStatus::PRESENT,
                        'reason'      => null,
                        'recorded_by' => $userId,
                        'recorded_at' => $stamp,
                        'is_late'     => $isLate ? 1 : 0,
                        'device_hash' => $deviceHash,
                        'updated_at'  => $stamp,
                    ]);

                $this->logChange((int) $existing['id'], (string) $existing['status'], AttendanceStatus::PRESENT, 'scan QR', $userId, $stamp);
            }

            $attendanceId = $existing === null ? (int) $this->db->insertID() : (int) $existing['id'];

            // FR-MNT-06: penanda kuning bila satu perangkat dipakai lebih dari satu akun.
            if ($deviceHash !== null && $deviceHash !== '') {
                $this->flagSharedDevice((int) $session['id'], $deviceHash);
            }

            $this->audit->log($userId, AuditLogger::ATTENDANCE_SCANNED, 'mentoring_attendance', (string) $attendanceId, [
                'session_id' => (int) $session['id'],
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            // Scan ganda yang benar-benar bersamaan: baris dari permintaan
            // pertama sudah tersimpan sebagai Hadir, jadi kembalikan hasil itu.
            $race = $this->findAttendance((int) $session['id'], $userId);

            if ($race !== null && $race['status'] === AttendanceStatus::PRESENT) {
                return ['ok' => true, 'already_recorded' => true, 'attendance' => $this->present($race)];
            }

            throw $e;
        }

        return [
            'ok'               => true,
            'already_recorded' => false,
            'attendance'       => $this->present($this->findAttendanceById($attendanceId)),
        ];
    }

    /**
     * FR-MNT-04: peserta mengisi Izin atau Sakit dengan alasan wajib.
     *
     * Diterima sampai grace_end_at; setelah tertutup 409.
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, attendance?: array<string, mixed>}
     */
    public function setOwnReason(array $actor, int $sessionId, string $status, string $reason): array
    {
        $session = $this->sessions->find($sessionId);

        if ($session === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $userId = (int) $actor['id'];

        if (! $this->isParticipantOfGroup($userId, (int) $session['group_id'], (string) $session['planned_date'])) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if (! in_array($status, AttendanceStatus::REASON_REQUIRED, true)) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['status' => ['Status harus izin atau sakit.']],
            ];
        }

        $reason = trim($reason);

        if ($reason === '') {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['reason' => ['Alasan wajib diisi.']],
            ];
        }

        if (mb_strlen($reason) > 255) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['reason' => ['Alasan maksimal 255 karakter.']],
            ];
        }

        $phase = SessionPhase::of($session);

        if (! SessionPhase::acceptsParticipantInput($phase)) {
            return ['ok' => false, 'error' => 'SESSION_CLOSED', 'status' => 409];
        }

        $existing = $this->findAttendance($sessionId, $userId);

        if ($existing !== null && ! AttendanceStatus::participantMaySet($existing['status'], $status)) {
            return ['ok' => false, 'error' => 'ATTENDANCE_LOCKED', 'status' => 409];
        }

        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            if ($existing === null) {
                $this->db->table('mentoring_attendances')->insert([
                    'session_id'        => $sessionId,
                    'user_id'           => $userId,
                    'group_id_snapshot' => (int) $session['group_id'],
                    'status'            => $status,
                    'reason'            => $reason,
                    'recorded_by'       => $userId,
                    'recorded_at'       => $stamp,
                    'is_late'           => 0,
                    'device_hash'       => null,
                    'is_flagged'        => 0,
                    'created_at'        => $stamp,
                    'updated_at'        => $stamp,
                ]);

                $attendanceId = (int) $this->db->insertID();
            } else {
                $this->db->table('mentoring_attendances')
                    ->where('id', $existing['id'])
                    ->update([
                        'status'      => $status,
                        'reason'      => $reason,
                        'recorded_by' => $userId,
                        'recorded_at' => $stamp,
                        'updated_at'  => $stamp,
                    ]);

                $attendanceId = (int) $existing['id'];

                $this->logChange($attendanceId, (string) $existing['status'], $status, $reason, $userId, $stamp);
            }

            $this->audit->log($userId, AuditLogger::ATTENDANCE_SET, 'mentoring_attendance', (string) $attendanceId, [
                'session_id' => $sessionId,
                'status'     => $status,
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return ['ok' => true, 'attendance' => $this->present($this->findAttendanceById($attendanceId))];
    }

    /**
     * FR-MNT-07: pembina menetapkan atau mengoreksi status, wajib beralasan.
     *
     * Setiap koreksi masuk mentoring_attendance_logs dengan pelaku, waktu,
     * nilai lama, nilai baru, dan alasan.
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, attendance?: array<string, mixed>}
     */
    public function mentorSet(array $actor, int $sessionId, int $userId, string $status, string $reason): array
    {
        $session = $this->sessions->findManageable($actor, $sessionId);

        if ($session === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if (! AttendanceStatus::isValid($status)) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['status' => ['Status tidak dikenal.']],
            ];
        }

        $reason = trim($reason);

        if ($reason === '') {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['reason' => ['Alasan koreksi wajib diisi.']],
            ];
        }

        if (mb_strlen($reason) > 255) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['reason' => ['Alasan koreksi maksimal 255 karakter.']],
            ];
        }

        if (! $this->isParticipantOfGroup($userId, (int) $session['group_id'], (string) $session['planned_date'])) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $existing = $this->findAttendance($sessionId, $userId);

        if ($existing !== null && ! AttendanceStatus::mentorMaySet($existing['status'], $status)) {
            return ['ok' => false, 'error' => 'NO_CHANGE', 'status' => 409];
        }

        $now   = TimeService::now();
        $stamp = TimeService::toStorage($now);
        $actorId = (int) $actor['id'];

        // Bab 9: koreksi dan lognya satu transaksi.
        $this->db->transBegin();

        try {
            if ($existing === null) {
                $this->db->table('mentoring_attendances')->insert([
                    'session_id'        => $sessionId,
                    'user_id'           => $userId,
                    'group_id_snapshot' => (int) $session['group_id'],
                    'status'            => $status,
                    'reason'            => $reason,
                    'recorded_by'       => $actorId,
                    'recorded_at'       => $stamp,
                    'is_late'           => AttendanceStatus::isLate($status, $now, $session) ? 1 : 0,
                    'device_hash'       => null,
                    'is_flagged'        => 0,
                    'created_at'        => $stamp,
                    'updated_at'        => $stamp,
                ]);

                $attendanceId = (int) $this->db->insertID();

                $this->logChange($attendanceId, null, $status, $reason, $actorId, $stamp);
            } else {
                $attendanceId = (int) $existing['id'];

                $this->db->table('mentoring_attendances')
                    ->where('id', $attendanceId)
                    ->update([
                        'status'      => $status,
                        'reason'      => $reason,
                        'recorded_by' => $actorId,
                        'recorded_at' => $stamp,
                        'updated_at'  => $stamp,
                    ]);

                $this->logChange($attendanceId, (string) $existing['status'], $status, $reason, $actorId, $stamp);
            }

            $this->audit->log($actorId, AuditLogger::ATTENDANCE_CORRECTED, 'mentoring_attendance', (string) $attendanceId, [
                'session_id' => $sessionId,
                'status'     => $status,
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return ['ok' => true, 'attendance' => $this->present($this->findAttendanceById($attendanceId))];
    }

    /**
     * FR-MNT-05: finalisasi otomatis.
     *
     * Peserta yang belum berstatus menjadi Alpa dengan alasan tetap
     * "Tidak mengisi hingga sesi ditutup". Menjalankan dua kali tidak
     * menggandakan karena baris yang sudah ada tidak disentuh lagi.
     *
     * @return array{sessions: int, created: int}
     */
    public function finalizeDueSessions(?string $nowUtc = null): array
    {
        $now = $nowUtc ?? TimeService::toStorage(TimeService::now());

        $due = $this->db->table('mentoring_sessions')
            ->where('status', 'scheduled')
            ->where('grace_end_at <', $now)
            ->get()
            ->getResultArray();

        $totalCreated = 0;

        foreach ($due as $session) {
            $totalCreated += $this->finalizeSession($session, $now);
        }

        return ['sessions' => count($due), 'created' => $totalCreated];
    }

    /**
     * Finalisasi satu sesi: tutup dan tandai Alpa yang belum mengisi.
     *
     * @param array<string, mixed> $session
     */
    public function finalizeSession(array $session, ?string $nowUtc = null): int
    {
        $now   = $nowUtc ?? TimeService::toStorage(TimeService::now());
        $id    = (int) $session['id'];

        // BR-09 / Bab 9: finalisasi idempoten dan seluruh barisnya (Alpa, log,
        // status sesi, audit) berada dalam satu transaksi. Klaim sesi lebih
        // dulu dengan syarat status masih scheduled agar dua proses yang
        // berjalan bersamaan tidak saling menimpa.
        $this->db->transBegin();

        try {
            $this->db->table('mentoring_sessions')
                ->where('id', $id)
                ->where('status', 'scheduled')
                ->update([
                    'status'       => 'closed',
                    'finalized_at' => $now,
                    'updated_at'   => $now,
                ]);

            if ($this->db->affectedRows() < 1) {
                // Sudah ditutup atau dibatalkan proses lain.
                $this->db->transCommit();

                return 0;
            }

            $members = $this->eligibleParticipantIds((int) $session['group_id'], (string) $session['planned_date']);
            $created = 0;

            foreach ($members as $userId) {
                if ($this->findAttendance($id, $userId) !== null) {
                    continue;
                }

                // Insert tanpa menggagalkan transaksi bila scan peserta tiba
                // bersamaan dan lebih dulu menyimpan barisnya (BR-09).
                $this->db->table('mentoring_attendances')->ignore(true)->insert([
                    'session_id'        => $id,
                    'user_id'           => $userId,
                    'group_id_snapshot' => (int) $session['group_id'],
                    'status'            => AttendanceStatus::ABSENT,
                    'reason'            => 'Tidak mengisi hingga sesi ditutup',
                    'recorded_by'       => null,
                    'recorded_at'       => $now,
                    'is_late'           => 0,
                    'device_hash'       => null,
                    'is_flagged'        => 0,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ]);

                if ($this->db->affectedRows() < 1) {
                    continue;
                }

                $attendanceId = (int) $this->db->insertID();

                $this->logChange($attendanceId, null, AttendanceStatus::ABSENT, 'finalisasi otomatis', null, $now);

                $created++;
            }

            $this->audit->log(null, AuditLogger::SESSION_FINALIZED, 'mentoring_session', (string) $id, [
                'absent_created' => $created,
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return $created;
    }

    /**
     * FR-MNT-05 / FR-MNT-10: finalisasi manual oleh pembina (POST .../finalize).
     *
     * Hanya sesudah grace_end_at lewat: selama fase terbuka/grace peserta
     * masih berhak mengisi sendiri, jadi finalisasi ditolak 409. Sesi yang
     * sudah closed dijawab idempoten dengan absent_created = 0; sesi batal
     * ditolak 409. Sesi di luar cakupan -> 404 (SEC-02).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, session?: array<string, mixed>, absent_created?: int}
     */
    public function finalizeManually(array $actor, int $sessionId): array
    {
        $session = $this->sessions->findManageable($actor, $sessionId);

        if ($session === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($session['status'] === 'cancelled') {
            return ['ok' => false, 'error' => 'ALREADY_CANCELLED', 'status' => 409];
        }

        if ($session['status'] === 'closed') {
            return [
                'ok'             => true,
                'session'        => $this->sessions->present($session),
                'absent_created' => 0,
            ];
        }

        if (SessionPhase::of($session) !== SessionPhase::CLOSED) {
            return ['ok' => false, 'error' => 'SESSION_NOT_CLOSED', 'status' => 409];
        }

        $created = $this->finalizeSession($session);

        return [
            'ok'             => true,
            'session'        => $this->sessions->present($this->sessions->find($sessionId)),
            'absent_created' => $created,
        ];
    }

    /**
     * FR-MNT-11: headcount fisik yang dicatat pembina.
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, session?: array<string, mixed>}
     */
    public function setHeadcount(array $actor, int $sessionId, int $headcount): array
    {
        $session = $this->sessions->findManageable($actor, $sessionId);

        if ($session === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($headcount < 0 || $headcount > 65535) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['headcount' => ['Headcount harus 0 sampai 65535.']],
            ];
        }

        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $this->db->table('mentoring_sessions')
                ->where('id', $sessionId)
                ->update(['headcount' => $headcount, 'updated_at' => $stamp]);

            $this->audit->log((int) $actor['id'], AuditLogger::HEADCOUNT_SET, 'mentoring_session', (string) $sessionId, [
                'headcount' => $headcount,
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return ['ok' => true, 'session' => $this->sessions->present($this->sessions->find($sessionId))];
    }

    /**
     * Peserta yang berhak dihadirkan pada tanggal sesi (BR-02).
     *
     * @return list<int>
     */
    public function eligibleParticipantIds(int $groupId, string $date): array
    {
        $rows = $this->db->table('group_memberships m')
            ->select('m.user_id')
            // FR-AUTH-08 / BR-15: histori tetap ada. Peserta yang sudah
            // dinonaktifkan tetap dihitung untuk tanggal ketika keanggotaannya
            // masih berjalan (left_date menutup keanggotaan sesuai BR-15);
            // pada tanggal sesudahnya ia tidak lagi eligible.
            ->join('users u', 'u.id = m.user_id')
            ->where('m.group_id', $groupId)
            ->where('u.role', 'user')
            ->where('m.joined_date <=', $date)
            ->groupStart()
                ->where('m.left_date', null)
                ->orWhere('m.left_date >=', $date)
            ->groupEnd()
            ->get()
            ->getResultArray();

        return array_values(array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $rows)));
    }

    /**
     * FR-MNT-06: tandai semua baris sesi pada perangkat yang dipakai lebih
     * dari satu akun. Tidak memblokir apa pun.
     */
    private function flagSharedDevice(int $sessionId, string $deviceHash): void
    {
        // FR-MNT-06 / BR-18: penanda perangkat mengikuti versi pengaturan yang
        // berlaku pada tanggal sesi (effective_from terbaru yang tidak melewati
        // tanggal sesi), bukan baris pertama yang dikembalikan database.
        $session = $this->db->table('mentoring_sessions')
            ->select('start_at, planned_date, timezone')
            ->where('id', $sessionId)
            ->get()
            ->getRowArray();

        $timezone = (string) ($session['timezone'] ?? config('Auth')->defaultTimezone);

        if ($session === null) {
            $date = TimeService::today($timezone);
        } elseif (! empty($session['start_at'])) {
            $date = TimeService::localDate(TimeService::fromStorage((string) $session['start_at']), $timezone);
        } else {
            $date = (string) ($session['planned_date'] ?? TimeService::today($timezone));
        }

        $setting = $this->db->table('app_settings')
            ->where('key', 'enable_device_flag')
            ->where('effective_from <=', $date)
            ->orderBy('effective_from', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();

        // Bisa dimatikan lewat enable_device_flag (FR-MNT-06).
        if ($setting !== null && (string) $setting['value'] === '0') {
            return;
        }

        $rows = $this->db->table('mentoring_attendances')
            ->select('id, user_id')
            ->where('session_id', $sessionId)
            ->where('device_hash', $deviceHash)
            ->get()
            ->getResultArray();

        if (count($rows) < 2) {
            return;
        }

        $stamp = TimeService::toStorage(TimeService::now());

        foreach ($rows as $row) {
            $this->db->table('mentoring_attendances')
                ->where('id', $row['id'])
                ->update([
                    'is_flagged' => 1,
                    'updated_at' => $stamp,
                ]);
        }
    }

    /**
     * FR-MNT-12: peserta yang perlu disapa — Alpa pada 2 sesi closed terakhir
     * berturut-turut (BR-13). Data yaumiyah dan halangan tidak dipakai.
     *
     * @return list<int>
     */
    public function consecutiveAbsentParticipantIds(int $groupId, int $limitSessions = 2): array
    {
        $sessions = $this->db->table('mentoring_sessions')
            ->select('id')
            ->where('group_id', $groupId)
            ->where('status', 'closed')
            ->orderBy('end_at', 'DESC')
            ->limit($limitSessions)
            ->get()
            ->getResultArray();

        if (count($sessions) < $limitSessions) {
            return [];
        }

        $sessionIds = array_map(static fn (array $r): int => (int) $r['id'], $sessions);

        $absent = $this->db->table('mentoring_attendances')
            ->select('user_id')
            ->whereIn('session_id', $sessionIds)
            ->where('status', AttendanceStatus::ABSENT)
            ->groupBy('user_id')
            ->having('COUNT(*) >=', $limitSessions)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $r): int => (int) $r['user_id'], $absent);
    }

    /**
     * FR-MNT-03, FR-MNT-04: riwayat kehadiran milik peserta sendiri, terbaru
     * lebih dulu. Hanya baris yang sudah tercatat (scan, izin/sakit, atau Alpa
     * hasil finalisasi) yang muncul.
     *
     * @param array<string, mixed> $filters status opsional (hadir|izin|sakit|alpa)
     *
     * @return list<array<string, mixed>>
     */
    public function historyForParticipant(int $userId, array $filters = []): array
    {
        $builder = $this->db->table('mentoring_attendances a')
            ->select('a.*, s.title AS session_title, s.planned_date, s.start_at, s.end_at, s.grace_end_at, s.timezone, s.status AS session_status')
            ->join('mentoring_sessions s', 's.id = a.session_id')
            ->where('a.user_id', $userId);

        if (! empty($filters['status'])) {
            $builder->where('a.status', (string) $filters['status']);
        }

        $rows = $builder
            ->orderBy('s.start_at', 'DESC')
            ->orderBy('a.id', 'DESC')
            ->get()
            ->getResultArray();

        return array_map(function (array $row): array {
            $timezone = (string) $row['timezone'];
            $session  = [
                'status'       => $row['session_status'],
                'start_at'     => $row['start_at'],
                'end_at'       => $row['end_at'],
                'grace_end_at' => $row['grace_end_at'],
            ];

            $item            = $this->present($row);
            $item['session'] = [
                'id'           => (int) $row['session_id'],
                'title'        => $row['session_title'],
                'planned_date' => $row['planned_date'],
                'start_at'     => $this->toLocal((string) $row['start_at'], $timezone),
                'end_at'       => $this->toLocal((string) $row['end_at'], $timezone),
                'timezone'     => $timezone,
                'status'       => $row['session_status'],
                'phase'        => SessionPhase::of($session),
            ];

            return $item;
        }, $rows);
    }

    /**
     * Daftar kehadiran satu sesi untuk pembina.
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, attendances?: list<array<string, mixed>>, session?: array<string, mixed>, summary?: array{headcount: int|null, hadir_count: int, difference: int|null, headcount_label: string}}
     */
    public function listForSession(array $actor, int $sessionId): array
    {
        $session = $this->sessions->findManageable($actor, $sessionId);

        if ($session === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $rows = $this->db->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->orderBy('user_id', 'ASC')
            ->get()
            ->getResultArray();

        $attendances = array_map(fn (array $r): array => $this->present($r), $rows);

        // FR-MNT-12: ringkasan headcount fisik vs hadir sistem untuk layar sesi.
        $hadirCount = count(array_filter(
            $attendances,
            static fn (array $row): bool => $row['status'] === AttendanceStatus::PRESENT
        ));
        $headcount  = $session['headcount'] === null ? null : (int) $session['headcount'];
        $difference = $headcount === null ? null : $headcount - $hadirCount;

        return [
            'ok'          => true,
            'session'     => $this->sessions->present($session),
            'attendances' => $attendances,
            'summary'     => [
                'headcount'       => $headcount,
                'hadir_count'     => $hadirCount,
                'difference'      => $difference,
                'headcount_label' => $headcount === null ? 'Jumlah belum dikonfirmasi' : (string) $difference,
            ],
        ];
    }

    /**
     * Riwayat koreksi satu baris kehadiran (FR-MNT-07).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, logs?: list<array<string, mixed>>}
     */
    public function logsForAttendance(array $actor, int $attendanceId): array
    {
        $attendance = $this->findAttendanceById($attendanceId);

        if ($attendance === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        if ($this->sessions->findManageable($actor, (int) $attendance['session_id']) === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404];
        }

        $rows = $this->db->table('mentoring_attendance_logs')
            ->where('attendance_id', $attendanceId)
            ->orderBy('created_at', 'ASC')
            ->get()
            ->getResultArray();

        return [
            'ok'   => true,
            'logs' => array_map(static fn (array $r): array => [
                'id'            => (int) $r['id'],
                'attendance_id' => (int) $r['attendance_id'],
                'actor_id'      => $r['actor_id'] === null ? null : (int) $r['actor_id'],
                'old_status'    => $r['old_status'],
                'new_status'    => $r['new_status'],
                'note'          => $r['note'],
                'created_at'    => $r['created_at'],
            ], $rows),
        ];
    }

    /**
     * Bentuk kehadiran untuk API.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function present(array $row): array
    {
        return [
            'id'                => (int) $row['id'],
            'session_id'        => (int) $row['session_id'],
            'user_id'           => (int) $row['user_id'],
            'group_id_snapshot' => (int) $row['group_id_snapshot'],
            'status'            => $row['status'],
            'reason'            => $row['reason'],
            'recorded_by'       => $row['recorded_by'] === null ? null : (int) $row['recorded_by'],
            'recorded_at'       => $row['recorded_at'],
            'is_late'           => (bool) $row['is_late'],
            'is_flagged'        => (bool) $row['is_flagged'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findAttendance(int $sessionId, int $userId): ?array
    {
        $row = $this->db->table('mentoring_attendances')
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        return $row === null ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findAttendanceById(int $attendanceId): ?array
    {
        $row = $this->db->table('mentoring_attendances')->where('id', $attendanceId)->get()->getRowArray();

        return $row === null ? null : $row;
    }

    /**
     * Catat perubahan status ke log koreksi (FR-MNT-07).
     *
     * Kolom mengikuti skema mentoring_attendance_logs: alasan disimpan di
     * `note`. Tidak ada session_id/user_id di tabel; keduanya diturunkan dari
     * baris kehadiran saat dibaca.
     */
    private function logChange(
        int $attendanceId,
        ?string $oldStatus,
        string $newStatus,
        string $note,
        ?int $actorId,
        string $stamp
    ): void {
        $this->db->table('mentoring_attendance_logs')->insert([
            'attendance_id' => $attendanceId,
            'actor_id'      => $actorId,
            'old_status'    => $oldStatus,
            'new_status'    => $newStatus,
            'note'          => $note,
            'created_at'    => $stamp,
            'updated_at'    => $stamp,
        ]);
    }

    /**
     * Apakah user adalah peserta kelompok pada tanggal sesi (BR-02).
     */
    private function isParticipantOfGroup(int $userId, int $groupId, string $date): bool
    {
        return in_array($userId, $this->eligibleParticipantIds($groupId, $date), true);
    }

    /**
     * qr_secret sesi. Disimpan VARBINARY; di SQLite berupa string.
     *
     * @param array<string, mixed> $session
     */
    private function qrSecret(array $session): string
    {
        $secret = $session['qr_secret'] ?? '';

        return is_resource($secret) ? (string) stream_get_contents($secret) : (string) $secret;
    }

    /**
     * UTC -> waktu lokal zona kelompok untuk ditampilkan (BR-01).
     */
    private function toLocal(string $utc, string $timezone): string
    {
        return TimeService::fromStorage($utc)
            ->setTimezone(new \DateTimeZone($timezone))
            ->format('Y-m-d H:i:s');
    }
}
