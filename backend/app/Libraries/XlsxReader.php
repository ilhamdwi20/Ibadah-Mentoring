<?php

namespace App\Libraries;

use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * Pembaca XLSX minimal tanpa dependensi (pasangan XlsxWriter).
 *
 * Server tidak memiliki ekstensi zip; berkas .xlsx dibaca langsung dari
 * central directory ZIP. Metode "stored" (0) dan "deflate" (8, lewat zlib)
 * didukung. Hanya lembar pertama yang dibaca dan sel teks/angka diekstrak
 * sebagai nilai literal, bukan rumus (SEC-07).
 */
final class XlsxReader
{
    private const MAX_ENTRY_BYTES = 5242880; // 5 MB per bagian XML

    /**
     * @return list<list<string>>
     */
    public static function readRows(string $binary): array
    {
        $files = self::extractEntries($binary);

        if ($files === []) {
            throw new RuntimeException('Berkas bukan XLSX yang valid.');
        }

        $shared = [];

        if (isset($files['xl/sharedStrings.xml'])) {
            $shared = self::parseSharedStrings($files['xl/sharedStrings.xml']);
        }

        $sheetXml = $files['xl/worksheets/sheet1.xml'] ?? null;

        if ($sheetXml === null) {
            foreach (array_keys($files) as $name) {
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name) === 1) {
                    $sheetXml = $files[$name];

                    break;
                }
            }
        }

        if ($sheetXml === null) {
            throw new RuntimeException('Lembar kerja tidak ditemukan di dalam berkas.');
        }

        return self::parseSheet($sheetXml, $shared);
    }

    /**
     * Extract stored/deflated entries from the ZIP central directory.
     *
     * @return array<string, string> name => contents (only XML entries)
     */
    private static function extractEntries(string $binary): array
    {
        $length = strlen($binary);

        if ($length < 22) {
            return [];
        }

        // Cari End of Central Directory dari belakang.
        $searchStart = max(0, $length - 65557);
        $eocdPos     = strrpos($binary, "PK\x05\x06", $searchStart);

        if ($eocdPos === false) {
            return [];
        }

        $eocd = unpack(
            'Vsig/vdisk/vcdDisk/ventriesDisk/ventriesTotal/VcdSize/VcdOffset/vcommentLen',
            substr($binary, $eocdPos, 22)
        );

        if ($eocd === false || $eocd['sig'] !== 0x06054b50) {
            return [];
        }

        $entries = (int) $eocd['entriesTotal'];
        $pos     = (int) $eocd['cdOffset'];
        $files   = [];

        for ($i = 0; $i < $entries; $i++) {
            if ($pos + 46 > $length) {
                break;
            }

            if (substr($binary, $pos, 4) !== "PK\x01\x02") {
                break;
            }

            $central = unpack(
                'Vsig/vmade/vneed/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdisk/viattr/Vattr/Voffset',
                substr($binary, $pos, 46)
            );

            if ($central === false) {
                break;
            }

            $nameLen  = (int) $central['nameLen'];
            $extraLen = (int) $central['extraLen'];
            $commentLen = (int) $central['commentLen'];
            $name     = substr($binary, $pos + 46, $nameLen);
            $name     = str_replace('\\', '/', $name);
            $name     = ltrim($name, '/');

            $dataPos = $pos + 46 + $nameLen + $extraLen + $commentLen;
            $pos     = $dataPos;

            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }

            // Hanya bagian XML yang dibutuhkan; abaikan media/gambar.
            if (! str_ends_with(strtolower($name), '.xml') && ! str_ends_with(strtolower($name), '.rels')) {
                continue;
            }

            $offset = (int) $central['offset'];

            if ($offset + 30 > $length || substr($binary, $offset, 4) !== "PK\x03\x04") {
                continue;
            }

            $local = unpack(
                'Vsig/vneed/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen',
                substr($binary, $offset, 30)
            );

            if ($local === false) {
                continue;
            }

            $dataStart = $offset + 30 + (int) $local['nameLen'] + (int) $local['extraLen'];
            $compSize  = (int) $central['compSize'];
            $uncompSize = (int) $central['uncompSize'];
            $method    = (int) $central['method'];

            if ($uncompSize > self::MAX_ENTRY_BYTES) {
                throw new RuntimeException('Isi berkas terlalu besar.');
            }

            $compressed = substr($binary, $dataStart, $compSize);

            if ($method === 0) {
                $data = $compressed;
            } elseif ($method === 8) {
                $data = @gzinflate($compressed);

                if ($data === false) {
                    throw new RuntimeException('Berkas terkompresi rusak.');
                }
            } else {
                throw new RuntimeException('Metode kompresi berkas tidak didukung.');
            }

            if (strlen($data) > self::MAX_ENTRY_BYTES) {
                throw new RuntimeException('Isi berkas terlalu besar.');
            }

            $files[$name] = $data;
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function parseSharedStrings(string $xml): array
    {
        $dom = self::loadXml($xml);
        $strings = [];

        foreach ($dom->getElementsByTagNameNS('*', 'si') as $si) {
            $strings[] = self::textOf($si);
        }

        return $strings;
    }

    /**
     * @param list<string> $shared
     *
     * @return list<list<string>>
     */
    private static function parseSheet(string $xml, array $shared): array
    {
        $dom  = self::loadXml($xml);
        $rows = [];

        foreach ($dom->getElementsByTagNameNS('*', 'row') as $rowEl) {
            if (! $rowEl instanceof DOMElement) {
                continue;
            }

            $rowIndex = (int) $rowEl->getAttribute('r');
            $cells    = [];
            $nextCol  = 0;

            foreach ($rowEl->getElementsByTagNameNS('*', 'c') as $cellEl) {
                if (! $cellEl instanceof DOMElement) {
                    continue;
                }

                $ref  = $cellEl->getAttribute('r');
                $col  = self::columnIndex($ref);
                $type = $cellEl->getAttribute('t');

                if ($col < 0) {
                    // Sel tanpa referensi kolom: pakai urutan berikutnya.
                    $col = $nextCol;
                }

                $nextCol = $col + 1;

                $value = '';

                if ($type === 'inlineStr') {
                    $value = self::textOf($cellEl);
                } else {
                    $v = null;

                    foreach ($cellEl->childNodes as $child) {
                        if ($child instanceof DOMElement && $child->localName === 'v') {
                            $v = $child->textContent;

                            break;
                        }
                    }

                    if ($type === 's') {
                        $idx = $v === null ? -1 : (int) $v;
                        $value = $shared[$idx] ?? '';
                    } elseif ($type === 'b') {
                        $value = $v === '1' ? 'TRUE' : ($v === '0' ? 'FALSE' : (string) $v);
                    } else {
                        // str (hasil rumus), e (error), atau angka biasa.
                        $value = (string) ($v ?? '');
                    }
                }

                if ($col >= 0) {
                    $cells[$col] = self::neutralise($value);
                }
            }

            $line = [];

            if ($cells !== []) {
                ksort($cells);
                $max = max(array_keys($cells));

                for ($c = 0; $c <= $max; $c++) {
                    $line[] = $cells[$c] ?? '';
                }
            }

            $rows[$rowIndex > 0 ? $rowIndex : count($rows) + 1] = $line;
        }

        if ($rows === []) {
            return [];
        }

        ksort($rows);
        $maxRow = max(array_keys($rows));
        $result = [];

        for ($r = 1; $r <= $maxRow; $r++) {
            $result[] = $rows[$r] ?? [];
        }

        return $result;
    }

    /**
     * SEC-07: teks dari berkas tidak boleh dieksekusi sebagai rumus saat
     * ditampilkan kembali di Excel/Sheets. Awalan berbahaya dinetralkan.
     *
     * Dipakai UserService saat impor baris mentah (mis. lewat API) sehingga
     * aturan yang sama berlaku baik untuk sel XLSX maupun baris mentah.
     */
    public static function neutraliseFormula(string $value): string
    {
        $value   = str_replace(["\r", "\n", "\0"], ' ', $value);
        $trimmed = ltrim($value);

        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t"], true)) {
            // Teks yang sudah dinetralkan (diawali kutip tunggal) tidak
            // dilapis lagi: impor melewati sel yang sudah dinetralkan XlsxReader.
            if (str_starts_with($value, "'")) {
                return trim($value);
            }

            return "'" . $trimmed;
        }

        return trim($value);
    }

    /**
     * SEC-07: teks dari berkas tidak boleh dieksekusi sebagai rumus saat
     * ditampilkan kembali di Excel/Sheets. Awalan berbahaya dinetralkan.
     */
    private static function neutralise(string $value): string
    {
        return self::neutraliseFormula($value);
    }

    private static function textOf(DOMElement $element): string
    {
        $text = '';

        foreach ($element->getElementsByTagNameNS('*', 't') as $t) {
            $text .= $t->textContent;
        }

        return $text;
    }

    private static function columnIndex(string $ref): int
    {
        if (preg_match('/^([A-Za-z]+)/', $ref, $m) !== 1) {
            return -1;
        }

        $letters = strtoupper($m[1]);
        $index   = 0;

        for ($i = 0; $i < strlen($letters); $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }

        return $index - 1;
    }

    private static function loadXml(string $xml): DOMDocument
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new RuntimeException('Isi XML berkas rusak.');
        }

        return $dom;
    }
}
