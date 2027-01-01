<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Libraries\ApiResponse;
use App\Libraries\QrTokenService;
use App\Libraries\SessionPhase;
use App\Services\AttendanceService;
use App\Services\AttendanceReportService;
use App\Services\ReportExportService;
use App\Services\SessionService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Sesi mentoring (FR-MNT-01, 02, 10, 14; BR-03, BR-08, BR-17).
 *
 * Semua endpoint di sini untuk pembina/super admin, kecuali yang berada di
 * MentoringParticipantController.
 */
class MentoringSessionsController extends BaseApiController
{
    /**
     * GET /api/v1/mentoring/sessions
     */
    public function index(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $filters = [];

        $groupIdParam = $this->request->getGet('group_id');

        if ($groupIdParam !== null && $groupIdParam !== '') {
            if (! ctype_digit((string) $groupIdParam) || (int) $groupIdParam <= 0) {
                return $this->fail('VALIDATION_ERROR', 'Filter group_id tidak valid.', 422, [
                    'group_id' => ['group_id harus bilangan bulat positif.'],
                ]);
            }

            $filters['group_id'] = (int) $groupIdParam;
        }

        $statusParam = $this->request->getGet('status');

        if ($statusParam !== null && $statusParam !== '') {
            if (! in_array((string) $statusParam, ['scheduled', 'cancelled', 'closed'], true)) {
                return $this->fail('VALIDATION_ERROR', 'Filter status tidak dikenal.', 422, [
                    'status' => ['status harus scheduled, cancelled, atau closed.'],
                ]);
            }

            $filters['status'] = (string) $statusParam;
        }

        $sessions = (new SessionService())->listForActor($actor, $filters);

        $p = $this->pagination();
        $offset = ($p['page'] - 1) * $p['per_page'];
        $total  = count($sessions);

        $items = array_slice($sessions, $offset, $p['per_page']);

        return $this->ok($items, ApiResponse::paginationMeta($p['page'], $p['per_page'], $total));
    }

    /**
     * POST /api/v1/mentoring/sessions (FR-MNT-01)
     */
    public function create(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new SessionService())->create($actor, $this->payload());

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        return $this->ok($result['session'], [], 201);
    }

    /**
     * GET /api/v1/mentoring/sessions/{id}
     */
    public function show(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $service = new SessionService();
        $session = $service->findManageable($actor, $id);

        if ($session === null) {
            return $this->notFound();
        }

        return $this->ok($service->present($session));
    }

    /**
     * PATCH /api/v1/mentoring/sessions/{id} (FR-MNT-10)
     */
    public function update(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new SessionService())->update($actor, $id, $this->payload());

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        return $this->ok($result['session']);
    }

    /**
     * POST /api/v1/mentoring/sessions/{id}/cancel (FR-MNT-10)
     */
    public function cancel(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $payload = $this->payload();

        $result = (new SessionService())->cancel($actor, $id, (string) ($payload['reason'] ?? ''));

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        return $this->ok($result['session']);
    }

    /**
     * POST /api/v1/mentoring/sessions/{id}/finalize (FR-MNT-05, FR-MNT-10)
     *
     * Finalisasi manual sesudah grace_end_at lewat. Idempoten: sesi yang sudah
     * closed dijawab 200 dengan absent_created = 0; sebelum grace berakhir
     * ditolak 409 karena peserta masih boleh mengisi sendiri.
     */
    public function finalize(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new AttendanceService())->finalizeManually($actor, $id);

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        return $this->ok([
            'session'        => $result['session'],
            'absent_created' => $result['absent_created'],
        ]);
    }

    /**
     * GET /api/v1/mentoring/sessions/{id}/qr (FR-MNT-02, BR-07, SEC-08)
     *
     * Hanya pembina kelompok yang bisa memintanya. Cache-Control: no-store.
     * qr_secret tidak pernah dikirim; yang dikirim hanya token 5 detik.
     */
    public function qr(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $session = (new SessionService())->findManageable($actor, $id);

        if ($session === null) {
            return $this->notFound();
        }

        if ($session['status'] === 'cancelled') {
            return $this->fail('SESSION_CLOSED', 'Sesi sudah dibatalkan.', 409);
        }

        $phase = SessionPhase::of($session);

        if (! SessionPhase::acceptsScan($phase)) {
            return $this->fail('SESSION_NOT_OPEN', 'Sesi belum dibuka atau sudah tertutup.', 409);
        }

        $secret = $session['qr_secret'];

        if (is_resource($secret)) {
            $secret = stream_get_contents($secret);
        }

        $current = QrTokenService::current((string) $secret, $id);

        $this->response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $this->response->setHeader('Pragma', 'no-cache');

        return $this->ok([
            'session_id'   => $id,
            'payload'      => QrTokenService::payload((string) $secret, $id),
            'expires_at'   => gmdate('c', $current['expires_at']),
            'seconds_left' => $current['seconds_left'],
        ]);
    }

    /**
     * GET /api/v1/mentoring/sessions/{id}/attendances (FR-MNT-11, 13)
     */
    public function attendances(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new AttendanceService())->listForSession($actor, $id);

        if (! $result['ok']) {
            return $this->fail($result['error'], $this->messageFor($result['error']), $result['status']);
        }

        // FR-MNT-12: selisih headcount fisik - hadir sistem tampil juga di
        // layar sesi (bukan hanya di laporan).
        return $this->ok($result['attendances'], [
            'session'           => $result['session'],
            'total'             => count($result['attendances']),
            'headcount_summary' => $result['summary'],
        ]);
    }

    /**
     * POST /api/v1/mentoring/sessions/{id}/attendances/{userId} (FR-MNT-07)
     *
     * Pembina menetapkan atau mengoreksi status; alasan wajib.
     */
    public function setAttendance(int $id, int $userId): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $payload = $this->payload();

        $result = (new AttendanceService())->mentorSet(
            $actor,
            $id,
            $userId,
            (string) ($payload['status'] ?? ''),
            (string) ($payload['reason'] ?? '')
        );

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

    /**
     * PUT /api/v1/mentoring/sessions/{id}/headcount (FR-MNT-11)
     */
    public function headcount(int $id): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $payload = $this->payload();

        $result = (new AttendanceService())->setHeadcount($actor, $id, (int) ($payload['headcount'] ?? -1));

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        return $this->ok($result['session']);
    }

    /**
     * GET /api/v1/mentoring/attendance-logs/{attendanceId} (FR-MNT-07)
     */
    public function attendanceLogs(int $attendanceId): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new AttendanceService())->logsForAttendance($actor, $attendanceId);

        if (! $result['ok']) {
            return $this->fail($result['error'], $this->messageFor($result['error']), $result['status']);
        }

        return $this->ok($result['logs']);
    }

    /**
     * GET /api/v1/mentoring/reports/attendance (FR-RPT-01, 06)
     */
    public function report(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $groupId     = (int) ($this->request->getGet('group_id') ?? 0);
        $periodType  = (string) ($this->request->getGet('period_type') ?? 'monthly');
        $periodStart = (string) ($this->request->getGet('period_start') ?? '');
        $periodEnd   = (string) ($this->request->getGet('period_end') ?? '');

        if ($periodStart === '' || $periodEnd === '') {
            return $this->fail('VALIDATION_ERROR', 'period_start dan period_end wajib diisi.', 422, [
                'period_start' => ['period_start wajib diisi.'],
                'period_end'   => ['period_end wajib diisi.'],
            ]);
        }

        $result = (new AttendanceReportService())->build($actor, $groupId, $periodType, $periodStart, $periodEnd);

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        return $this->ok($result['report']);
    }

    /**
     * GET /api/v1/mentoring/reports/attendance/export?format=xlsx|pdf (FR-RPT-02, 03)
     *
     * Hanya lewat endpoint terautentikasi; tidak ada berkas yang disimpan di
     * ruang publik. Setiap unduhan dicatat di audit_logs (EXPORT_GENERATED).
     */
    public function export(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $format = (string) ($this->request->getGet('format') ?? 'xlsx');

        $groupId     = (int) ($this->request->getGet('group_id') ?? 0);
        $periodType  = (string) ($this->request->getGet('period_type') ?? 'monthly');
        $periodStart = (string) ($this->request->getGet('period_start') ?? '');
        $periodEnd   = (string) ($this->request->getGet('period_end') ?? '');

        if ($periodStart === '' || $periodEnd === '') {
            return $this->fail('VALIDATION_ERROR', 'period_start dan period_end wajib diisi.', 422, [
                'period_start' => ['period_start wajib diisi.'],
                'period_end'   => ['period_end wajib diisi.'],
            ]);
        }

        $result = (new ReportExportService())->export(
            $actor,
            $groupId,
            $periodType,
            $periodStart,
            $periodEnd,
            $format
        );

        if (! $result['ok']) {
            return $this->fail(
                $result['error'],
                $this->messageFor($result['error']),
                $result['status'],
                $result['fields'] ?? []
            );
        }

        $this->response->setHeader('Content-Type', $result['content_type']);
        $this->response->setHeader('Content-Disposition', 'attachment; filename="' . $result['filename'] . '"');
        $this->response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $this->response->setHeader('Pragma', 'no-cache');
        $this->response->setBody($result['binary']);

        return $this->response;
    }

    /**
     * GET /api/v1/mentoring/reports/needs-greeting (FR-RPT-04)
     */
    public function needsGreeting(): ResponseInterface
    {
        $actor = $this->user();

        if ($actor === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $groupId = (int) ($this->request->getGet('group_id') ?? 0);

        $result = (new AttendanceReportService())->needsGreeting($actor, $groupId);

        if (! $result['ok']) {
            return $this->fail($result['error'], $this->messageFor($result['error']), $result['status']);
        }

        return $this->ok(['user_ids' => $result['user_ids']]);
    }

    private function messageFor(string $code): string
    {
        return match ($code) {
            'NOT_FOUND'        => 'Sumber daya tidak ditemukan.',
            'VALIDATION_ERROR' => 'Data tidak valid.',
            'SESSION_CLOSED'   => 'Sesi sudah tertutup.',
            'SESSION_NOT_OPEN' => 'Sesi belum dibuka atau sudah tertutup.',
            'SESSION_NOT_CLOSED' => 'Sesi belum melewati masa grace; finalisasi belum dapat dilakukan.',
            'ALREADY_CANCELLED' => 'Sesi sudah dibatalkan.',
            'ATTENDANCE_LOCKED' => 'Status kehadiran tidak dapat diubah.',
            'NO_CHANGE'        => 'Status kehadiran sudah sama.',
            default            => 'Permintaan tidak dapat diproses.',
        };
    }
}
