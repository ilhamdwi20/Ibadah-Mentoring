<?php

namespace App\Libraries;

/**
 * BR-08 Siklus hidup sesi.
 *
 * Status tersimpan hanya scheduled, cancelled, closed. "Fase" diturunkan dari
 * waktu server, tidak pernah disimpan, sehingga tidak bisa basi:
 *
 *   belum_dibuka : now < start_at - 30 menit          (PO-13)
 *   terbuka      : start_at - 30 menit .. < end_at
 *   grace        : end_at .. grace_end_at
 *   tertutup     : now > grace_end_at, atau cancelled
 *
 * grace_end_at = end_at + 15 menit.
 */
final class SessionPhase
{
    public const BEFORE_OPEN  = 'belum_dibuka';
    public const OPEN         = 'terbuka';
    public const GRACE        = 'grace';
    public const CLOSED       = 'tertutup';

    /** Sesungguhnya berapa menit sebelum start_at peserta sudah boleh scan (PO-13). */
    public const OPEN_LEAD_MINUTES = 30;

    /** Panjang grace setelah end_at (BR-08). */
    public const GRACE_MINUTES = 15;

    /**
     * Fase sesi pada waktu server tertentu.
     *
     * @param array<string, mixed> $session
     */
    public static function of(array $session, ?\DateTimeImmutable $now = null): string
    {
        $now = $now ?? TimeService::now();

        // Sesi batal selalu tertutup, apa pun waktunya (FR-MNT-10).
        if (($session['status'] ?? '') === 'cancelled') {
            return self::CLOSED;
        }

        $start    = TimeService::fromStorage((string) $session['start_at']);
        $end      = TimeService::fromStorage((string) $session['end_at']);
        $graceEnd = TimeService::fromStorage((string) $session['grace_end_at']);

        if ($now > $graceEnd) {
            return self::CLOSED;
        }

        if ($now >= $end) {
            return self::GRACE;
        }

        $openFrom = $start->modify(sprintf('-%d minutes', self::OPEN_LEAD_MINUTES));

        if ($now >= $openFrom) {
            return self::OPEN;
        }

        return self::BEFORE_OPEN;
    }

    /**
     * Apakah peserta boleh mengisi sesuatu (scan, izin, sakit) pada fase ini.
     */
    public static function acceptsParticipantInput(string $phase): bool
    {
        return in_array($phase, [self::BEFORE_OPEN, self::OPEN, self::GRACE], true);
    }

    /**
     * Apakah peserta boleh scan pada fase ini. Izin dan sakit masih diterima
     * sebelum sesi dibuka, scan belum.
     */
    public static function acceptsScan(string $phase): bool
    {
        return in_array($phase, [self::OPEN, self::GRACE], true);
    }

    /**
     * grace_end_at dari end_at (BR-08).
     */
    public static function graceEndFor(string $endAt): string
    {
        return TimeService::fromStorage($endAt)
            ->modify(sprintf('+%d minutes', self::GRACE_MINUTES))
            ->format(TimeService::STORAGE_FORMAT);
    }

    /**
     * Batas waktu akhir sesi, dipakai job finalisasi.
     */
    public static function isPastGrace(array $session, ?\DateTimeImmutable $now = null): bool
    {
        $now = $now ?? TimeService::now();

        return $now > TimeService::fromStorage((string) $session['grace_end_at']);
    }
}
