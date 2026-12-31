<?php

namespace App\Controllers\Api\V1;

use App\Models\UserModel;
use App\Services\ConsentService;
use App\Services\PrayerPreferenceService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * /api/v1/me (FR-AUTH-03, FR-PRV-01).
 *
 * Reachable while must_change_password = 1, so a new account can read the
 * privacy notice and accept it before it is allowed to do anything else.
 */
class MeController extends BaseApiController
{
    /**
     * GET /api/v1/me
     */
    public function show(): ResponseInterface
    {
        $user = $this->user();

        if ($user === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $consents = new ConsentService();

        return $this->ok([
            'user'     => UserModel::present($user),
            'consents' => [
                'privacy'          => $consents->isGranted((int) $user['id'], 'privacy'),
                'halangan'         => $consents->isGranted((int) $user['id'], 'halangan'),
                'exact_percentage' => $consents->isGranted((int) $user['id'], 'exact_percentage'),
            ],
            'privacy_notice_version' => $consents->currentPrivacyNotice()['version'] ?? null,
            'prayer_preference'      => (new PrayerPreferenceService())->get((int) $user['id']),
        ]);
    }

    /**
     * PUT /api/v1/me/prayer-preference (FR-PRY-02)
     *
     * Body: { "city": "<kode kota>" }
     */
    public function prayerPreference(): ResponseInterface
    {
        $user = $this->user();

        if ($user === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        return $this->respondService((new PrayerPreferenceService())->set($user, $this->payload()));
    }

    /**
     * POST /api/v1/me/consents (FR-PRV-01)
     *
     * Body: { "type": "privacy" | "halangan" | "exact_percentage" }
     *
     * The user grants consent to themselves; an admin can never do it for them
     * (BR-14).
     */
    public function grantConsent(): ResponseInterface
    {
        $user = $this->user();

        if ($user === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $payload = $this->payload();
        $type    = (string) ($payload['type'] ?? '');

        if ($type === '') {
            return $this->fail('VALIDATION_ERROR', 'Jenis persetujuan wajib diisi.', 422, [
                'type' => ['Jenis persetujuan wajib diisi.'],
            ]);
        }

        // BR-19: exact_percentage only applies to a female participant.
        if ($type === 'exact_percentage' && $user['gender'] !== 'P') {
            return $this->fail(
                'NOT_APPLICABLE',
                'Persetujuan persentase tepat hanya berlaku untuk peserta perempuan.',
                422
            );
        }

        $result = (new ConsentService())->grant((int) $user['id'], $type);

        if (! $result['ok']) {
            return $this->fail($result['error'] ?? 'VALIDATION_ERROR', 'Jenis persetujuan tidak dikenal.', $result['status'] ?? 422);
        }

        $consents = new ConsentService();

        return $this->ok([
            'type'             => $type,
            'granted'          => true,
            'privacy_notice_version' => $consents->currentPrivacyNotice()['version'] ?? null,
        ]);
    }

    /**
     * DELETE /api/v1/me/consents/{type} (FR-PRV-01, BR-20)
     */
    public function revokeConsent(string $type): ResponseInterface
    {
        $user = $this->user();

        if ($user === null) {
            return $this->fail('UNAUTHENTICATED', 'Sesi tidak ditemukan.', 401);
        }

        $result = (new ConsentService())->revoke((int) $user['id'], $type);

        if (! $result['ok']) {
            return $this->fail(
                $result['error'] ?? 'NOT_FOUND',
                $result['error'] === 'CONSENT_NOT_FOUND'
                    ? 'Persetujuan tidak ditemukan.'
                    : 'Jenis persetujuan tidak dikenal.',
                $result['status'] ?? 404
            );
        }

        return $this->ok(['type' => $type, 'revoked' => true]);
    }
}
