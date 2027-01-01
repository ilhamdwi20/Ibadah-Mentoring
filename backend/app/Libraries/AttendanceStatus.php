<?php

namespace App\Libraries;

/**
 * BR-09 Status kehadiran.
 *
 * Tabel transisi (dari -> ke, oleh siapa):
 *
 *   kosong             -> hadir            peserta (scan), pembina (manual)
 *   kosong             -> izin | sakit     peserta (alasan wajib), pembina
 *   kosong             -> alpa             sistem saat finalisasi, pembina
 *   izin | sakit       -> hadir            scan, pembina
 *   izin  <-> sakit                        peserta sebelum tertutup, pembina
 *   hadir              -> izin|sakit|alpa  pembina saja
 *   alpa               -> status lain      pembina saja
 *
 * Setiap tindakan pembina wajib beralasan dan tercatat.
 */
final class AttendanceStatus
{
    public const PRESENT = 'hadir';
    public const EXCUSED = 'izin';
    public const SICK    = 'sakit';
    public const ABSENT  = 'alpa';

    /** Semua status yang dikenal. */
    public const ALL = [self::PRESENT, self::EXCUSED, self::SICK, self::ABSENT];

    /** Status yang memerlukan alasan (FR-MNT-04). */
    public const REASON_REQUIRED = [self::EXCUSED, self::SICK];

    /**
     * Apakah peserta boleh memindahkan $from -> $to sendiri?
     *
     * Peserta hanya boleh mengisi dari kosong, atau menukar izin/sakit
     * selama sesi belum tertutup (BR-09).
     */
    public static function participantMaySet(?string $from, string $to): bool
    {
        if (! in_array($to, self::ALL, true)) {
            return false;
        }

        // Kosong -> hadir hanya lewat scan; dari sisi aturan izin ini
        // diperbolehkan, dan pembatas fase/registrasi yang menjaga sisanya.
        if ($from === null || $from === '') {
            return true;
        }

        // Izin <-> sakit boleh ditukar peserta sebelum sesi tertutup.
        if (in_array($from, self::REASON_REQUIRED, true) && in_array($to, self::REASON_REQUIRED, true)) {
            return $from !== $to;
        }

        return false;
    }

    /**
     * Apakah pembina boleh memindahkan $from -> $to?
     *
     * Pembina boleh menetapkan status apa pun, asalkan beralasan, kecuali
     * hadir -> hadir (tidak ada perubahan).
     */
    public static function mentorMaySet(?string $from, string $to): bool
    {
        if (! in_array($to, self::ALL, true)) {
            return false;
        }

        return $from !== $to;
    }

    /** PO-08: penanda terlambat bila tercatat lebih dari 15 menit sesudah mulai. */
    public const LATE_AFTER_MINUTES = 15;

    /**
     * Status yang menandai peserta terlambat.
     *
     * PO-08: terlambat adalah status hadir yang dicatat lebih dari 15 menit
     * sesudah start_at (bukan sekadar lewat start_at, dan bukan sesudah
     * end_at). Persentase kehadiran tidak terpengaruh.
     */
    public static function isLate(string $status, \DateTimeImmutable $recordedAt, array $session): bool
    {
        if ($status !== self::PRESENT) {
            return false;
        }

        $start = TimeService::fromStorage((string) $session['start_at']);

        return $recordedAt > $start->modify(sprintf('+%d minutes', self::LATE_AFTER_MINUTES));
    }

    /**
     * Status mayoritas untuk handler tidak dikenal.
     */
    public static function isValid(?string $status): bool
    {
        return $status !== null && in_array($status, self::ALL, true);
    }
}
