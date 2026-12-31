<?php

namespace App\Controllers\Api\V1;

use App\Libraries\ApiResponse;
use App\Libraries\AttendanceStatus;
use App\Libraries\RateLimiter;
use App\Services\AttendanceService;
use App\Services\SessionService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Sisi peserta: scan QR, izin/sakit sendiri, dan melihat sesi kelompoknya
 * (FR-MNT-03, 04; BR-02, BR-08).
 *
 * Semua endpoint di sini hanya mengembalikan data milik peserta sendiri.
 * Sesi kelompok lain dibalas 404, bukan 403 (SEC-02).
 */
class MentoringParticipantController extends BaseApiController
{
    /**
     * GET /api/v1/mentoring/my-sessions
     *
     * Daftar sesi pada kelompok tempat peserta terdaftar, beserta status
     * kehadirannya sendiri. Hanya sesi yang belum lewat masa tampil.
     */
    public function mySessions(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $service = new SessionService();
        $sessions = $service->listForParticipant((int) $actor['id']);

        $attendance = new AttendanceService();
        $items = [];

        foreach ($sessions as $session) {
            $row = $service->present($session);
            $mine = $attendance->findAttendance((int) $session['id'], (int) $actor['id']);

            $row['my_attendance'] = $mine === null ? null : $attendance->present($mine);
            $items[] = $row;
        }

        return $this->ok($items);
    }

    /**
     * GET /api/v1/mentoring/my-sessions/{id}
     *
     * Satu sesi kelompok peserta. Di luar kelompoknya -> 404 (SEC-02).
     */
    public function mySession(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $service = new SessionService();
        $session = $service->findForParticipant((int) $actor['id'], $id);

        if ($session === null) {
            return $this->notFound();
        }

        $attendance = new AttendanceService();

        $row = $service->present($session);
        $mine = $attendance->findAttendance($id, (int) $actor['id']);

        $row['my_attendance'] = $mine === null ? null : $attendance->present($mine);

        return $this->ok($row);
    }

    /**
     * POST /api/v1/mentoring/scan
     *
     * Tanpa form tambahan. Isi `qr` adalah string IHM1.<session_id>.<token>.
     * `device_hash` dikirim klien (hash perangkat, bukan ID mentah) untuk
     * penanda kuning FR-MNT-06.
     */
    public function scan(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        // SEC-09: scan dibatasi 10 permintaan per menit per akun, bukan per IP.
        $limit = (new RateLimiter())->attempt(
            'scan:' . (int) $actor['id'],
            (int) config('Auth')->scanMaxAttemptsPerMinute,
            60
        );

        if ($limit['limited']) {
            $this->response->setHeader('Retry-After', (string) $limit['retry_after']);

            return $this->fail(
                'TOO_MANY_ATTEMPTS',
                'Terlalu banyak percobaan scan. Coba lagi beberapa saat lagi.',
                429
            );
        }

        $payload = $this->payload();

        $qr         = (string) ($payload['qr'] ?? '');
        $deviceHash = isset($payload['device_hash']) ? (string) $payload['device_hash'] : null;

        // Hash perangkat harus 64 hex (SHA-256) bila dikirim.
        if ($deviceHash !== null && $deviceHash !== '' && preg_match('/^[a-f0-9]{64}$/i', $deviceHash) !== 1) {
            return $this->fail('VALIDATION_ERROR', 'device_hash tidak valid.', 422, [
                'device_hash' => ['device_hash harus 64 karakter hex.'],
            ]);
        }

        $result = (new AttendanceService())->scan($actor, $qr, $deviceHash === '' ? null : $deviceHash);

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        // PRD Bab 9: scan ulang mengembalikan hasil pertama; already_recorded
        // memberi tahu klien bahwa baris ini sudah ada sebelumnya.
        $data                    = $result['attendance'];
        $data['already_recorded'] = (bool) ($result['already_recorded'] ?? false);

        return $this->ok($data);
    }

    /**
     * GET /api/v1/mentoring/attendance/history (FR-MNT-03, FR-MNT-04)
     *
     * Riwayat kehadiran milik peserta sendiri, terbaru lebih dulu.
     */
    public function history(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $filters     = [];
        $statusParam = $this->request->getGet('status');

        if ($statusParam !== null && $statusParam !== '') {
            if (! in_array((string) $statusParam, AttendanceStatus::ALL, true)) {
                return $this->fail('VALIDATION_ERROR', 'Filter status tidak dikenal.', 422, [
                    'status' => ['status harus hadir, izin, sakit, atau alpa.'],
                ]);
            }

            $filters['status'] = (string) $statusParam;
        }

        $rows = (new AttendanceService())->historyForParticipant((int) $actor['id'], $filters);

        $p      = $this->pagination();
        $offset = ($p['page'] - 1) * $p['per_page'];
        $total  = count($rows);

        return $this->ok(
            array_slice($rows, $offset, $p['per_page']),
            ApiResponse::paginationMeta($p['page'], $p['per_page'], $total)
        );
    }

    /**
     * POST /api/v1/mentoring/sessions/{id}/excuse (FR-MNT-04)
     *
     * Izin atau Sakit dengan alasan wajib, sampai grace_end_at.
     */
    public function excuse(int $sessionId): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $payload = $this->payload();

        $status = (string) ($payload['status'] ?? '');
        $reason = (string) ($payload['reason'] ?? '');

        if (! in_array($status, AttendanceStatus::REASON_REQUIRED, true)) {
            return $this->fail('VALIDATION_ERROR', 'Status harus izin atau sakit.', 422, [
                'status' => ['Status harus izin atau sakit.'],
            ]);
        }

        $result = (new AttendanceService())->setOwnReason($actor, $sessionId, $status, $reason);

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        return $this->ok($result['attendance']);
    }

    private function messageFor(string $code): string
    {
        return match ($code) {
            'NOT_FOUND'         => 'Sumber daya tidak ditemukan.',
            'VALIDATION_ERROR'  => 'Data tidak valid.',
            'SESSION_NOT_OPEN'  => 'Sesi belum dibuka atau sudah tertutup.',
            'SESSION_CLOSED'    => 'Sesi sudah tertutup.',
            'INVALID_QR'        => 'QR sudah kedaluwarsa. Pindai ulang.',
            'ATTENDANCE_LOCKED' => 'Status kehadiran tidak dapat diubah.',
            'TOO_MANY_ATTEMPTS' => 'Terlalu banyak percobaan scan. Coba lagi beberapa saat lagi.',
            default             => 'Permintaan tidak dapat diproses.',
        };
    }
}
