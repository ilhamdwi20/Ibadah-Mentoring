<?php

namespace App\Libraries;

/**
 * Penulis XLSX minimal tanpa dependensi.
 *
 * Server ini tidak memiliki ekstensi zip, jadi berkas .xlsx (yang pada dasarnya
 * arsip ZIP berisi XML) disusun sendiri dengan metode "stored" (tanpa
 * kompresi). Hasilnya dibaca Excel, LibreOffice, dan Google Sheets.
 *
 * Cakupan sengaja kecil: beberapa lembar, sel teks dan angka. Cukup untuk
 * laporan kehadiran (Absensi, Rekap Kehadiran, Notulensi).
 */
final class XlsxWriter
{
    /** @var list<array{name: string, rows: array<int, array<int, mixed>>}> */
    private array $sheets = [];

    /**
     * @param array<int, array<int, mixed>> $rows baris sel; null = kosong
     */
    public function addSheet(string $name, array $rows): self
    {
        $this->sheets[] = ['name' => $this->safeSheetName($name), 'rows' => $rows];

        return $this;
    }

    public function toString(): string
    {
        $files = [];

        $files['[Content_Types].xml'] = $this->contentTypes();
        $files['_rels/.rels']         = $this->rootRels();
        $files['xl/workbook.xml']     = $this->workbook();
        $files['xl/_rels/workbook.xml.rels'] = $this->workbookRels();

        foreach ($this->sheets as $i => $sheet) {
            $files['xl/worksheets/sheet' . ($i + 1) . '.xml'] = $this->worksheet($sheet['rows']);
        }

        return $this->zip($files);
    }

    private function contentTypes(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';

        foreach ($this->sheets as $i => $sheet) {
            $xml .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml"'
                . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return $xml . '</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbook(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';

        foreach ($this->sheets as $i => $sheet) {
            $xml .= '<sheet name="' . $this->escape($sheet['name']) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }

        return $xml . '</sheets></workbook>';
    }

    private function workbookRels(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

        foreach ($this->sheets as $i => $sheet) {
            $xml .= '<Relationship Id="rId' . ($i + 1) . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                . ' Target="worksheets/sheet' . ($i + 1) . '.xml"/>';
        }

        return $xml . '</Relationships>';
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     */
    private function worksheet(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        $rowNumber = 1;

        foreach ($rows as $cells) {
            $xml .= '<row r="' . $rowNumber . '">';

            $col = 0;

            foreach ($cells as $value) {
                $ref = $this->columnLetter($col) . $rowNumber;

                if (is_int($value) || is_float($value)) {
                    $xml .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
                } elseif ($value !== null && $value !== '') {
                    $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
                        . $this->escape((string) $value) . '</t></is></c>';
                }

                $col++;
            }

            $xml .= '</row>';
            $rowNumber++;
        }

        return $xml . '</sheetData></worksheet>';
    }

    private function columnLetter(int $index): string
    {
        $letter = '';
        $index++;

        while ($index > 0) {
            $mod    = ($index - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $index  = intdiv($index - 1, 26);
        }

        return $letter;
    }

    private function escape(string $value): string
    {
        // Buang karakter kontrol yang tidak sah di XML.
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? $value;

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function safeSheetName(string $name): string
    {
        $name = preg_replace('/[\[\]\*\/\\\\\?:]/', ' ', $name) ?? $name;
        $name = trim($name);

        if ($name === '') {
            $name = 'Sheet';
        }

        return mb_substr($name, 0, 31);
    }

    /**
     * ZIP sederhana (metode 0 = stored).
     *
     * @param array<string, string> $files nama => isi
     */
    private function zip(array $files): string
    {
        $local   = '';
        $central = '';
        $offset  = 0;
        $count   = 0;

        foreach ($files as $name => $data) {
            $crc  = crc32($data);
            $size = strlen($data);

            $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, 0, 0, $crc, $size, $size, strlen($name), 0);

            $local .= $header . $name . $data;

            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0x0800,
                0,
                0,
                0,
                $crc,
                $size,
                $size,
                strlen($name),
                0,
                0,
                0,
                0,
                0,
                $offset
            ) . $name;

            $offset += strlen($header) + strlen($name) + $size;
            $count++;
        }

        $end = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($local), 0);

        return $local . $central . $end;
    }
}
