<?php

namespace App\Services;

use App\Libraries\AuditLogger;
use App\Libraries\XlsxWriter;
use App\Libraries\YaumiyahRules;
use CodeIgniter\Database\BaseConnection;
use Dompdf\Dompdf;

/**
 * Ekspor laporan yaumiyah (FR-RPT-02, FR-RPT-03; BR-19).
 *
 * Excel dan PDF A4 landscape hanya memuat identitas kelompok/periode, tabel
 * peserta (nama + capaian per komponen), dan ringkasan jumlah orang per
 * kategori tanpa rata-rata. Tidak ada kode U, tanggal halangan, jumlah hari,
 * pembagi, atau nama admin.
 */
final class YaumiyahReportExportService
{
    private BaseConnection $db;
    private YaumiyahReportService $reports;

    public function __construct(?BaseConnection $db = null, ?YaumiyahReportService $reports = null)
    {
        $this->db      = $db ?? db_connect();
        $this->reports = $reports ?? new YaumiyahReportService($this->db);
    }

    /**
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, binary?: string, filename?: string, content_type?: string, report?: array<string, mixed>}
     */
    public function export(
        array $actor,
        int $groupId,
        string $periodType,
        string $periodStart,
        string $periodEnd,
        string $format
    ): array {
        $format = strtolower($format);

        if (! in_array($format, ['xlsx', 'pdf'], true)) {
            return [
                'ok'     => false,
                'error'  => 'VALIDATION_ERROR',
                'status' => 422,
                'fields' => ['format' => ['format harus xlsx atau pdf.']],
            ];
        }

        $result = $this->reports->build($actor, $groupId, $periodType, $periodStart, $periodEnd);

        if (! $result['ok']) {
            return $result;
        }

        $report = $result['report'];
        $binary = $format === 'pdf' ? $this->pdf($report) : $this->xlsx($report);

        // FR-RPT-03: unduhan tercatat; tidak ada berkas yang disimpan publik.
        (new AuditLogger($this->db))->log(
            (int) $actor['id'],
            AuditLogger::EXPORT_GENERATED,
            'yaumiyah_report',
            (string) $groupId,
            [
                'format'       => $format,
                'period_type'  => $periodType,
                'period_start' => $periodStart,
                'period_end'   => $periodEnd,
            ]
        );

        return [
            'ok'           => true,
            'binary'       => $binary,
            'filename'     => $this->filename($report, $format),
            'content_type' => $format === 'pdf'
                ? 'application/pdf'
                : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'report'       => $report,
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    public function xlsx(array $report): string
    {
        $writer = new XlsxWriter();
        $writer->addSheet('Rekap Yaumiyah', $this->rekapSheet($report));
        $writer->addSheet('Ringkasan Kategori', $this->summarySheet($report));

        return $writer->toString();
    }

    /**
     * @param array<string, mixed> $report
     */
    public function pdf(array $report): string
    {
        $dompdf = new Dompdf(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]);
        $dompdf->loadHtml($this->html($report), 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * @param array<string, mixed> $report
     */
    public function filename(array $report, string $extension): string
    {
        return sprintf(
            'yaumiyah-%d-%s-%s.%s',
            (int) $report['group_id'],
            (string) $report['period_start'],
            (string) $report['period_end'],
            $extension
        );
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<array<int, mixed>>
     */
    private function rekapSheet(array $report): array
    {
        $rows   = $this->metaRows($report);
        $header = ['No', 'Nama'];

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $header[] = YaumiyahRules::LABELS[$component];
        }

        $rows[] = $header;

        foreach ($report['rows'] as $i => $row) {
            $line = [$i + 1, (string) $row['name']];

            foreach (YaumiyahRules::COMPONENTS as $component) {
                $line[] = (string) ($row['components'][$component]['label'] ?? '—');
            }

            $rows[] = $line;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<array<int, mixed>>
     */
    private function summarySheet(array $report): array
    {
        $rows   = $this->metaRows($report);
        $rows[] = ['Komponen', '<50%', '50–79%', '≥80%', 'Tidak dinilai'];

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $counts = $report['summary'][$component] ?? [];
            $rows[] = [
                YaumiyahRules::LABELS[$component],
                (int) ($counts[YaumiyahRules::CATEGORY_LT50] ?? 0),
                (int) ($counts[YaumiyahRules::CATEGORY_MID] ?? 0),
                (int) ($counts[YaumiyahRules::CATEGORY_HIGH] ?? 0),
                (int) ($counts[YaumiyahRules::CATEGORY_NONE] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<array<int, mixed>>
     */
    private function metaRows(array $report): array
    {
        return [
            ['Kelompok', (string) $report['group_name']],
            ['Periode', $this->periodLabel($report)],
            ['Status', (string) $report['status_label']],
            ['Metode', (string) $report['method']],
            ['Dibuat', (string) $report['generated_at']],
            [],
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    private function periodLabel(array $report): string
    {
        $type = match ((string) $report['period_type']) {
            'cycle'  => 'Siklus',
            'yearly' => 'Tahunan',
            default  => 'Bulanan',
        };

        return sprintf('%s, %s s.d. %s', $type, $report['period_start'], $report['period_end']);
    }

    /**
     * @param array<string, mixed> $report
     */
    private function html(array $report): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $head = '<div class="head">'
            . '<h1>Laporan Yaumiyah — ' . $e($report['group_name']) . '</h1>'
            . '<p>Periode: ' . $e($this->periodLabel($report)) . '</p>'
            . '<p>Status: <strong>' . $e($report['status_label']) . '</strong></p>'
            . '<p>Metode: ' . $e($report['method']) . '</p>'
            . '<p>Dibuat: ' . $e($report['generated_at']) . '</p>'
            . '</div>';

        $rekap = '<h2>Rekap Yaumiyah</h2><table><thead><tr><th>No</th><th class="left">Nama</th>';

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $rekap .= '<th>' . $e(YaumiyahRules::LABELS[$component]) . '</th>';
        }

        $rekap .= '</tr></thead><tbody>';

        foreach ($report['rows'] as $i => $row) {
            $rekap .= '<tr><td>' . ($i + 1) . '</td><td class="left">' . $e($row['name']) . '</td>';

            foreach (YaumiyahRules::COMPONENTS as $component) {
                $rekap .= '<td>' . $e($row['components'][$component]['label'] ?? '—') . '</td>';
            }

            $rekap .= '</tr>';
        }

        $rekap .= '</tbody></table>';

        $summary = '<h2>Ringkasan Kategori</h2><table><thead><tr>'
            . '<th class="left">Komponen</th><th>&lt;50%</th><th>50–79%</th><th>≥80%</th><th>Tidak dinilai</th>'
            . '</tr></thead><tbody>';

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $counts = $report['summary'][$component] ?? [];
            $summary .= '<tr><td class="left">' . $e(YaumiyahRules::LABELS[$component]) . '</td>'
                . '<td>' . (int) ($counts[YaumiyahRules::CATEGORY_LT50] ?? 0) . '</td>'
                . '<td>' . (int) ($counts[YaumiyahRules::CATEGORY_MID] ?? 0) . '</td>'
                . '<td>' . (int) ($counts[YaumiyahRules::CATEGORY_HIGH] ?? 0) . '</td>'
                . '<td>' . (int) ($counts[YaumiyahRules::CATEGORY_NONE] ?? 0) . '</td></tr>';
        }

        $summary .= '</tbody></table>';

        $style = 'body{font-family:"DejaVu Sans",sans-serif;font-size:10px;color:#111}'
            . 'h1{font-size:16px;margin:0 0 6px}h2{font-size:12px;margin:14px 0 6px}'
            . 'p{margin:2px 0}.head{margin-bottom:8px}'
            . 'table{width:100%;border-collapse:collapse;margin-bottom:8px}'
            . 'th,td{border:1px solid #999;padding:3px 5px;text-align:center;vertical-align:top}'
            . 'th{background:#eee}.left{text-align:left}'
            . '@page{margin:18mm 12mm}';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . $style
            . '</style></head><body>' . $head . $rekap . $summary . '</body></html>';
    }
}
