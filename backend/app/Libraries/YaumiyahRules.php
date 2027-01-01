<?php

namespace App\Libraries;

/**
 * Aturan yaumiyah (BR-04, BR-05, BR-11, BR-18, BR-19, BR-21).
 *
 * Konstanta dan format tampilan dibagi antara layanan peserta, laporan
 * pembina, dan ekspor agar angka di JSON, Excel, dan PDF selalu sama.
 */
final class YaumiyahRules
{
    /** @var list<string> */
    public const COMPONENTS = [
        'jamaah',
        'qiyam',
        'dhuha',
        'rawatib',
        'matsurat_am',
        'matsurat_pm',
        'fasting',
        'tilawah',
    ];

    /** Komponen yang disimpan di yaumiyah_daily_logs (7 kolom). @var list<string> */
    public const LOG_COMPONENTS = [
        'jamaah',
        'qiyam',
        'dhuha',
        'rawatib',
        'matsurat_am',
        'matsurat_pm',
        'fasting',
    ];

    /** Komponen yang punya target tersimpan (jamaah selalu 5 x days). @var list<string> */
    public const TARGET_COMPONENTS = [
        'qiyam',
        'dhuha',
        'rawatib',
        'matsurat_am',
        'matsurat_pm',
        'fasting',
        'tilawah',
    ];

    /** @var list<string> */
    public const BOOLEAN_COMPONENTS = [
        'qiyam',
        'dhuha',
        'rawatib',
        'matsurat_am',
        'matsurat_pm',
        'fasting',
    ];

    /** Selalu dikecualikan pada tanggal halangan (BR-04). @var list<string> */
    public const ALWAYS_EXCLUDED = [
        'jamaah',
        'qiyam',
        'dhuha',
        'rawatib',
        'fasting',
    ];

    /** @var array<string, string> */
    public const LABELS = [
        'jamaah'      => 'Jamaah',
        'qiyam'       => 'Qiyamul Lail',
        'dhuha'       => 'Dhuha',
        'rawatib'     => 'Rawatib',
        'matsurat_am' => "Al-Ma'tsurat Pagi",
        'matsurat_pm' => "Al-Ma'tsurat Petang",
        'fasting'     => 'Puasa',
        'tilawah'     => 'Tilawah',
    ];

    public const CATEGORY_LT50  = '<50%';
    public const CATEGORY_MID   = '50–79%';
    public const CATEGORY_HIGH  = '≥80%';
    public const CATEGORY_NONE  = 'tidak_dinilai';

    /** @var list<string> */
    public const CATEGORIES = [
        self::CATEGORY_LT50,
        self::CATEGORY_MID,
        self::CATEGORY_HIGH,
        self::CATEGORY_NONE,
    ];

    public static function isDate(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Apakah komponen dikecualikan pada tanggal halangan.
     */
    public static function isExcluded(string $component, bool $excludesTilawah, bool $excludesMatsurat): bool
    {
        if (in_array($component, self::ALWAYS_EXCLUDED, true)) {
            return true;
        }

        if ($component === 'tilawah') {
            return $excludesTilawah;
        }

        if ($component === 'matsurat_am' || $component === 'matsurat_pm') {
            return $excludesMatsurat;
        }

        return false;
    }

    /**
     * Kategori BR-19 untuk peserta perempuan tanpa persetujuan exact_percentage.
     */
    public static function categoryFor(?float $percentage): string
    {
        if ($percentage === null) {
            return self::CATEGORY_NONE;
        }

        if ($percentage < 50.0) {
            return self::CATEGORY_LT50;
        }

        if ($percentage < 80.0) {
            return self::CATEGORY_MID;
        }

        return self::CATEGORY_HIGH;
    }

    /**
     * Tampilan persentase tepat: maksimal 100% (PO-09), tanpa nol berlebih.
     */
    public static function formatExact(?float $percentage): string
    {
        if ($percentage === null) {
            return '—';
        }

        $capped = min(100.0, max(0.0, $percentage));

        return self::trimNumber($capped, 2) . '%';
    }

    public static function trimNumber(float $value, int $decimals = 2): string
    {
        $text = number_format($value, $decimals, '.', '');

        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
