<?php

namespace App\Services;

use App\Libraries\AttendanceStatus;
use App\Libraries\AuditLogger;
use App\Libraries\XlsxWriter;
use CodeIgniter\Database\BaseConnection;
use Dompdf\Dompdf;

/**
 * Ekspor laporan kehadiran (FR-RPT-02, FR-RPT-03).
 *
 * Excel berisi tiga lembar: Absensi, Rekap Kehadiran, Notulensi. PDF A4
 * landscape memuat isi yang sama. Isi laporan dihasilkan AttendanceReportService
 * sehingga angka di JSON, Excel, dan PDF selalu sama.
 *
 * FR-RPT-02: tabel peserta tidak memuat nama admin, kode pengguna, tanggal
 * halangan, jumlah hari, maupun pembagi.
 */
final class ReportExportService
{
    private const STATUS_LABELS = [
        AttendanceStatus::PRESENT => 'Hadir',
        AttendanceStatus::EXCUSED => 'Izin',
        AttendanceStatus::SICK    => 'Sakit',
        AttendanceStatus::ABSENT  => 'Alpa',
    ];

    private BaseConnection $db;
    private AttendanceReportService $reports;

    public function __construct(?BaseConnection $db = null, ?AttendanceReportService $reports = null)
    {
        $this->db      = $db ?? db_connect();
        $this->reports = $reports ?? new AttendanceReportService($this->db);
    }

    /**
     * Ekspor laporan kehadiran untuk aktor, lengkap dengan pemeriksaan cakupan
     * kelompok (SEC-02 -> 404) dan pencatatan unduhan (FR-RPT-03).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, fields?: array<string, list<string>>, binary?: string, filename?: string, content_type?: string, report?: array<string, mixed>}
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
            'attendance_report',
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
     * Bangun berkas Excel (.xlsx) dari laporan.
     *
     * @param array<string, mixed> $report keluaran AttendanceReportService::build()['report']
     */
    public function xlsx(array $report): string
    {
        $writer = new XlsxWriter();

        $writer->addSheet('Rekap Kehadiran', $this->rekapSheet($report));
        $writer->addSheet('Absensi', $this->absensiSheet($report));
        $writer->addSheet('Notulensi', $this->notulensiSheet($report));

        return $writer->toString();
    }

    /**
     * Bangun berkas PDF A4 landscape dari laporan.
     *
     * @param array<string, mixed> $report keluaran AttendanceReportService::build()['report']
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
     * Nama berkas unduhan yang aman (tanpa spasi / karakter khusus).
     *
     * @param array<string, mixed> $report
     */
    public function filename(array $report, string $extension): string
    {
        return sprintf(
            'kehadiran-%d-%s-%s.%s',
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
        $rows = $this->metaRows($report);
        $rows[] = ['No', 'Nama', 'Hadir', 'Izin', 'Sakit', 'Alpa', 'Terlambat', 'Sesi Closed', 'Persentase', 'Status'];

        foreach ($report['rows'] as $i => $row) {
            $rows[] = [
                $i + 1,
                (string) $row['name'],
                (int) $row['hadir'],
                (int) $row['izin'],
                (int) $row['sakit'],
                (int) $row['alpa'],
                (int) $row['terlambat'],
                (int) $row['sesi_closed'],
                (string) $row['percentage_label'],
                (string) $report['status_label'],
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<array<int, mixed>>
     */
    private function absensiSheet(array $report): array
    {
        $sessions = $report['session_rows'];
        $rows     = $this->metaRows($report);

        $header = ['No', 'Nama'];

        foreach ($sessions as $session) {
            $header[] = $this->sessionLabel($session);
        }

        $rows[] = $header;

        $matrix = $this->attendanceMatrix($report);

        foreach ($report['rows'] as $i => $participant) {
            $line = [$i + 1, (string) $participant['name']];

            foreach ($sessions as $session) {
                $status = $matrix[(int) $session['id']][(int) $participant['user_id']] ?? null;
                $line[] = $status === null ? '-' : (self::STATUS_LABELS[$status] ?? $status);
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
    private function notulensiSheet(array $report): array
    {
        $rows = $this->metaRows($report);
        $rows[] = [
            'No', 'Tanggal', 'Judul', 'Pemateri', 'Notulensi',
            'Headcount', 'Hadir Sistem', 'Selisih (Headcount - Hadir)',
        ];

        foreach ($report['session_rows'] as $i => $session) {
            $rows[] = [
                $i + 1,
                (string) $session['date'],
                (string) $session['title'],
                (string) ($session['speaker'] ?? ''),
                (string) ($session['notes'] ?? ''),
                $session['headcount'] === null ? 'Belum diisi' : (int) $session['headcount'],
                (int) $session['hadir_count'],
                (string) $session['headcount_label'],
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<array<int, string>>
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
     * @param array<string, mixed> $session
     */
    private function sessionLabel(array $session): string
    {
        $label = (string) $session['date'] . ' ' . (string) $session['title'];

        return mb_strlen($label) > 60 ? mb_substr($label, 0, 57) . '...' : $label;
    }

    /**
     * Peta session_id -> user_id -> status kehadiran.
     *
     * @param array<string, mixed> $report
     *
     * @return array<int, array<int, string>>
     */
    private function attendanceMatrix(array $report): array
    {
        $matrix = [];

        foreach ($report['session_rows'] as $session) {
            $sessionId = (int) $session['id'];

            $rows = $this->db->table('mentoring_attendances')
                ->select('user_id, status')
                ->where('session_id', $sessionId)
                ->get()
                ->getResultArray();

            foreach ($rows as $row) {
                $matrix[$sessionId][(int) $row['user_id']] = (string) $row['status'];
            }
        }

        return $matrix;
    }

    /**
     * @param array<string, mixed> $report
     */
    private function html(array $report): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $head = '<div class="head">'
            . '<h1>Laporan Kehadiran — ' . $e($report['group_name']) . '</h1>'
            . '<p>Periode: ' . $e($this->periodLabel($report)) . '</p>'
            . '<p>Status: <strong>' . $e($report['status_label']) . '</strong></p>'
            . '<p>Metode: ' . $e($report['method']) . '</p>'
            . '<p>Dibuat: ' . $e($report['generated_at']) . '</p>'
            . '</div>';

        // Rekap
        $rekap = '<h2>Rekap Kehadiran</h2><table><thead><tr>'
            . '<th>No</th><th>Nama</th><th>Hadir</th><th>Izin</th><th>Sakit</th><th>Alpa</th>'
            . '<th>Terlambat</th><th>Sesi Closed</th><th>Persentase</th>'
            . '</tr></thead><tbody>';

        foreach ($report['rows'] as $i => $row) {
            $rekap .= '<tr>'
                . '<td>' . ($i + 1) . '</td>'
                . '<td class="left">' . $e($row['name']) . '</td>'
                . '<td>' . (int) $row['hadir'] . '</td>'
                . '<td>' . (int) $row['izin'] . '</td>'
                . '<td>' . (int) $row['sakit'] . '</td>'
                . '<td>' . (int) $row['alpa'] . '</td>'
                . '<td>' . (int) $row['terlambat'] . '</td>'
                . '<td>' . (int) $row['sesi_closed'] . '</td>'
                . '<td>' . $e($row['percentage_label']) . '</td>'
                . '</tr>';
        }

        $rekap .= '</tbody></table>';

        // Absensi
        $absensi = '<h2>Absensi</h2><table class="small"><thead><tr><th>No</th><th class="left">Nama</th>';

        foreach ($report['session_rows'] as $session) {
            $absensi .= '<th>' . $e($this->sessionLabel($session)) . '</th>';
        }

        $absensi .= '</tr></thead><tbody>';
        $matrix  = $this->attendanceMatrix($report);

        foreach ($report['rows'] as $i => $participant) {
            $absensi .= '<tr><td>' . ($i + 1) . '</td><td class="left">' . $e($participant['name']) . '</td>';

            foreach ($report['session_rows'] as $session) {
                $status = $matrix[(int) $session['id']][(int) $participant['user_id']] ?? null;
                $absensi .= '<td>' . $e($status === null ? '-' : (self::STATUS_LABELS[$status] ?? $status)) . '</td>';
            }

            $absensi .= '</tr>';
        }

        $absensi .= '</tbody></table>';

        // Notulensi
        $notulensi = '<h2>Notulensi</h2><table><thead><tr>'
            . '<th>No</th><th>Tanggal</th><th>Judul</th><th>Pemateri</th><th>Notulensi</th>'
            . '<th>Headcount</th><th>Hadir Sistem</th><th>Selisih</th>'
            . '</tr></thead><tbody>';

        foreach ($report['session_rows'] as $i => $session) {
            $notulensi .= '<tr>'
                . '<td>' . ($i + 1) . '</td>'
                . '<td>' . $e($session['date']) . '</td>'
                . '<td class="left">' . $e($session['title']) . '</td>'
                . '<td class="left">' . $e($session['speaker'] ?? '') . '</td>'
                . '<td class="left">' . nl2br($e($session['notes'] ?? '')) . '</td>'
                . '<td>' . $e($session['headcount'] === null ? 'Belum diisi' : (string) $session['headcount']) . '</td>'
                . '<td>' . (int) $session['hadir_count'] . '</td>'
                . '<td>' . $e($session['headcount_label']) . '</td>'
                . '</tr>';
        }

        $notulensi .= '</tbody></table>';

        $style = 'body{font-family:"DejaVu Sans",sans-serif;font-size:10px;color:#111}'
            . 'h1{font-size:16px;margin:0 0 6px}h2{font-size:12px;margin:14px 0 6px}'
            . 'p{margin:2px 0}.head{margin-bottom:8px}'
            . 'table{width:100%;border-collapse:collapse;margin-bottom:8px}'
            . 'th,td{border:1px solid #999;padding:3px 5px;text-align:center;vertical-align:top}'
            . 'th{background:#eee}.left{text-align:left}.small{font-size:8px}'
            . '@page{margin:18mm 12mm}';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . $style
            . '</style></head><body>' . $head . $rekap . $absensi . $notulensi . '</body></html>';
    }
}
