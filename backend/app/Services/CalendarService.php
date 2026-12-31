<?php

namespace App\Services;

use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Kalender Hijriah dan pengingat puasa sunnah (FR-PRY-05..07, BR-12, PO-22).
 *
 * Sumber kalender: algoritma tabular Kuwaiti (deterministik, tanpa layanan
 * eksternal saat runtime). hijri_offset (-1/0/+1) dari app_settings menggeser
 * tanggal Hijriah yang tampil; nilai yang berlaku diambil dari baris dengan
 * effective_from terbaru yang tidak melewati tanggal tersebut (BR-18).
 */
final class CalendarService
{
    public const SOURCE = 'tabular-kuwaiti';

    /**
     * @var list<string>
     */
    private const HIJRI_MONTHS = [
        1  => 'Muharram',
        2  => 'Safar',
        3  => 'Rabiul Awal',
        4  => 'Rabiul Akhir',
        5  => 'Jumadil Awal',
        6  => 'Jumadil Akhir',
        7  => 'Rajab',
        8  => "Sya'ban",
        9  => 'Ramadhan',
        10 => 'Syawal',
        11 => "Dzulqa'dah",
        12 => 'Dzulhijjah',
    ];

    /**
     * @var array<int, string>
     */
    private const WEEKDAYS = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * GET /api/v1/calendar/hijri?date=YYYY-MM-DD
     *
     * @param array<string, mixed> $query
     *
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, status?: int, message?: string, fields?: array<string, string|list<string>>}
     */
    public function hijri(array $query): array
    {
        $date = $this->resolveDate($query);

        if (is_array($date)) {
            return $date;
        }

        $offset = $this->offsetFor($date);

        return [
            'ok'   => true,
            'data' => [
                'gregorian'     => $date,
                'hijri'         => $this->toHijri($date, $offset),
                'offset'        => $offset,
                'source'        => self::SOURCE,
                'offset_source' => 'app_settings.hijri_offset',
            ],
        ];
    }

    /**
     * GET /api/v1/calendar/fasting?date=YYYY-MM-DD
     *
     * Mengembalikan status puasa sunnah hari itu dan pengingat malam untuk
     * besok (banner H-1 setelah Maghrib). Hari yang dikecualikan BR-12 tidak
     * pernah menghasilkan pengingat.
     *
     * @param array<string, mixed> $query
     *
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, status?: int, message?: string, fields?: array<string, string|list<string>>}
     */
    public function fasting(array $query): array
    {
        $date = $this->resolveDate($query);

        if (is_array($date)) {
            return $date;
        }

        $offset  = $this->offsetFor($date);
        $today   = $this->fastingOn($date, $offset);
        $tomorrow = $this->fastingOn(TimeService::addDays($date, 1), $offset);

        return [
            'ok'   => true,
            'data' => [
                'date'            => $date,
                'offset'          => $offset,
                'source'          => self::SOURCE,
                'today'           => $today,
                'tomorrow'        => $tomorrow,
                'reminder_tonight' => [
                    'show'        => $tomorrow['is_fasting_day'],
                    'target_date' => $tomorrow['date'],
                    'hijri'       => $tomorrow['hijri'],
                    'reasons'     => $tomorrow['reasons'],
                    'message'     => $tomorrow['is_fasting_day']
                        ? sprintf(
                            'Besok %s puasa sunnah (%s).',
                            $tomorrow['date'],
                            implode(', ', array_map([$this, 'reasonLabel'], $tomorrow['reasons']))
                        )
                        : null,
                ],
            ],
        ];
    }

    /**
     * Nilai hijri_offset yang berlaku pada tanggal (BR-18).
     */
    public function offsetFor(string $date): int
    {
        $row = $this->db->table('app_settings')
            ->where('key', 'hijri_offset')
            ->where('effective_from <=', $date)
            ->orderBy('effective_from', 'DESC')
            ->get()
            ->getRowArray();

        $value = $row === null ? 0 : (int) $row['value'];

        return in_array($value, [-1, 0, 1], true) ? $value : 0;
    }

    /**
     * Konversi tanggal Gregorian ke Hijriah memakai algoritma Kuwaiti.
     * Offset menggeser tanggal Gregorius sebanyak offset hari sebelum konversi
     * sehingga +1 memajukan tanggal Hijriah satu hari.
     *
     * @return array{day: int, month: int, year: int, month_name: string, formatted: string}
     */
    public function toHijri(string $gregorianDate, int $offset = 0): array
    {
        $shifted = TimeService::addDays($gregorianDate, $offset);
        [$year, $month, $day] = array_map('intval', explode('-', $shifted));

        $jd = $this->gregorianToJdn($year, $month, $day);

        $l = $jd - 1948440 + 10632;
        $n = intdiv($l - 1, 10631);
        $l = $l - 10631 * $n + 354;

        $j = (intdiv(10985 - $l, 5316) * intdiv(50 * $l, 17719))
            + (intdiv($l, 5670) * intdiv(43 * $l, 15238));

        $l = $l
            - (intdiv(30 - $j, 15) * intdiv(17719 * $j, 50))
            - (intdiv($j, 16) * intdiv(15238 * $j, 43))
            + 29;

        $hMonth = intdiv(24 * $l, 709);
        $hDay   = $l - intdiv(709 * $hMonth, 24);
        $hYear  = 30 * $n + $j - 30;

        $hMonth = max(1, min(12, $hMonth));
        $name   = self::HIJRI_MONTHS[$hMonth];

        return [
            'day'        => $hDay,
            'month'      => $hMonth,
            'year'       => $hYear,
            'month_name' => $name,
            'formatted'  => sprintf('%d %s %d H', $hDay, $name, $hYear),
        ];
    }

    /**
     * Aturan puasa sunnah BR-12 untuk satu tanggal.
     *
     * @return array<string, mixed>
     */
    public function fastingOn(string $date, int $offset): array
    {
        $hijri    = $this->toHijri($date, $offset);
        $weekday  = (int) (new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('N');
        $reasons  = [];
        $excluded = [];

        $month = $hijri['month'];
        $day   = $hijri['day'];

        if ($month === 9) {
            $excluded[] = 'ramadhan';
        }

        if ($month === 10 && $day === 1) {
            $excluded[] = 'idul_fitri';
        }

        if ($month === 12 && $day >= 10 && $day <= 13) {
            $excluded[] = 'hari_haram_puasa';
        }

        if ($excluded === []) {
            if ($weekday === 1 || $weekday === 4) {
                $reasons[] = 'senin_kamis';
            }

            // Ayyamul Bidh: 13-15 setiap bulan, kecuali Dzulhijjah hanya 14-15.
            $isAyyamulBidh = $month === 12
                ? in_array($day, [14, 15], true)
                : in_array($day, [13, 14, 15], true);

            if ($isAyyamulBidh) {
                $reasons[] = 'ayyamul_bidh';
            }
        }

        return [
            'date'             => $date,
            'weekday'          => $weekday,
            'weekday_name'     => self::WEEKDAYS[$weekday],
            'hijri'            => $hijri,
            'is_excluded'      => $excluded !== [],
            'exclusion_reasons' => $excluded,
            'is_fasting_day'   => $excluded === [] && $reasons !== [],
            'reasons'          => $reasons,
        ];
    }

    public function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'senin_kamis' => 'Senin-Kamis',
            'ayyamul_bidh' => 'Ayyamul Bidh',
            default       => $reason,
        };
    }

    private function gregorianToJdn(int $year, int $month, int $day): int
    {
        $a = intdiv(14 - $month, 12);
        $y = $year + 4800 - $a;
        $m = $month + 12 * $a - 3;

        return $day
            + intdiv(153 * $m + 2, 5)
            + 365 * $y
            + intdiv($y, 4)
            - intdiv($y, 100)
            + intdiv($y, 400)
            - 32045;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return string|array{ok: false, error: string, status: int, message: string, fields: array<string, string|list<string>>}
     */
    private function resolveDate(array $query): string|array
    {
        $date = isset($query['date']) && trim((string) $query['date']) !== ''
            ? trim((string) $query['date'])
            : TimeService::today((string) config('Auth')->defaultTimezone);

        $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            return [
                'ok'      => false,
                'error'   => 'VALIDATION_ERROR',
                'status'  => 422,
                'message' => 'Parameter tidak valid.',
                'fields'  => ['date' => ['date harus berformat YYYY-MM-DD.']],
            ];
        }

        return $date;
    }
}
