<?php

namespace App\Libraries;

/**
 * Zona waktu kota berdasarkan provinsi (FR-PRY-02).
 *
 * Nilai yang disimpan adalah tiga zona yang dipakai platform (BR-01):
 * Asia/Jakarta (WIB), Asia/Makassar (WITA), Asia/Jayapura (WIT). Zona perangkat
 * pengguna tidak pernah memengaruhi jadwal sholat.
 */
final class PrayerTimezones
{
    /**
     * @var array<string, string>
     */
    private const PROVINCE_TIMEZONES = [
        // WIB
        'Aceh'                        => 'Asia/Jakarta',
        'Sumatera Utara'              => 'Asia/Jakarta',
        'Sumatera Barat'              => 'Asia/Jakarta',
        'Riau'                        => 'Asia/Jakarta',
        'Kepulauan Riau'              => 'Asia/Jakarta',
        'Jambi'                       => 'Asia/Jakarta',
        'Bengkulu'                    => 'Asia/Jakarta',
        'Sumatera Selatan'            => 'Asia/Jakarta',
        'Kepulauan Bangka Belitung'   => 'Asia/Jakarta',
        'Lampung'                     => 'Asia/Jakarta',
        'Banten'                      => 'Asia/Jakarta',
        'DKI Jakarta'                 => 'Asia/Jakarta',
        'Jawa Barat'                  => 'Asia/Jakarta',
        'Jawa Tengah'                 => 'Asia/Jakarta',
        'D.I. Yogyakarta'             => 'Asia/Jakarta',
        'Jawa Timur'                  => 'Asia/Jakarta',
        'Kalimantan Barat'            => 'Asia/Jakarta',
        'Kalimantan Tengah'           => 'Asia/Jakarta',
        // WITA
        'Bali'                        => 'Asia/Makassar',
        'Nusa Tenggara Barat'         => 'Asia/Makassar',
        'Nusa Tenggara Timur'         => 'Asia/Makassar',
        'Kalimantan Selatan'          => 'Asia/Makassar',
        'Kalimantan Timur'            => 'Asia/Makassar',
        'Kalimantan Utara'            => 'Asia/Makassar',
        'Sulawesi Utara'              => 'Asia/Makassar',
        'Gorontalo'                   => 'Asia/Makassar',
        'Sulawesi Tengah'             => 'Asia/Makassar',
        'Sulawesi Barat'              => 'Asia/Makassar',
        'Sulawesi Selatan'            => 'Asia/Makassar',
        'Sulawesi Tenggara'           => 'Asia/Makassar',
        // WIT
        'Maluku'                      => 'Asia/Jayapura',
        'Maluku Utara'                => 'Asia/Jayapura',
        'Papua'                       => 'Asia/Jayapura',
        'Papua Barat'                 => 'Asia/Jayapura',
        'Papua Barat Daya'            => 'Asia/Jayapura',
        'Papua Tengah'                => 'Asia/Jayapura',
        'Papua Pegunungan'            => 'Asia/Jayapura',
        'Papua Selatan'               => 'Asia/Jayapura',
    ];

    public static function forProvince(string $province): string
    {
        $key = trim($province);

        if (isset(self::PROVINCE_TIMEZONES[$key])) {
            return self::PROVINCE_TIMEZONES[$key];
        }

        // Provinsi baru di tanah Papua/Maluku tetap WIT.
        if (str_starts_with($key, 'Papua') || str_starts_with($key, 'Maluku')) {
            return 'Asia/Jayapura';
        }

        return 'Asia/Jakarta';
    }

    public static function zoneLabel(string $timezone): string
    {
        return match ($timezone) {
            'Asia/Makassar'  => 'WITA',
            'Asia/Jayapura'  => 'WIT',
            default          => 'WIB',
        };
    }
}
