<?php

namespace App\Services;

use App\Libraries\TimeService;
use App\Libraries\YaumiyahRules;
use CodeIgniter\Database\BaseConnection;

/**
 * Log harian yaumiyah dan entri tilawah (FR-YMY-01..03, FR-YMY-09; BR-04,
 * BR-05, BR-06, BR-16, BR-21).
 *
 * PATCH per kolom memakai row_version (409 VERSION_CONFLICT). Entri tilawah
 * memakai idempotency_key. Kunci waktu: log_date <= hari ini <= log_date + 1,
 * hari ini mengikuti zona waktu kelompok (BR-01, BR-06).
 */
final class YaumiyahLogService
{
    private YaumiyahCalculator $calc;
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null, ?YaumiyahCalculator $calc = null)
    {
        $this->db   = $db ?? db_connect();
        $this->calc = $calc ?? new YaumiyahCalculator($this->db);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $query
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: list<array<string, mixed>>, meta?: array<string, mixed>}
     */
    public function listLogs(array $actor, array $query = []): array
    {
        $guard = $this->calc->guardParticipantActor($actor);

        if ($guard !== null) {
            return $guard;
        }

        $userId = (int) $actor['id'];
        $date   = isset($query['date']) ? (string) $query['date'] : null;
        $from   = isset($query['from']) ? (string) $query['from'] : null;
        $to     = isset($query['to']) ? (string) $query['to'] : null;

        if ($date !== null && $date !== '') {
            if (! YaumiyahRules::isDate($date)) {
                return $this->validation(['date' => ['date harus berformat YYYY-MM-DD.']]);
            }

            $from = $date;
            $to   = $date;
        } else {
            if (($from === null || $from === '') && ($to === null || $to === '')) {
                $context = $this->calc->currentContext($userId);

                if ($context === null) {
                    return $this->notParticipant();
                }

                $from = (string) $context['cycle']['start_date'];
                $to   = $context['today'];
            } elseif ($from === null || $from === '' || $to === null || $to === '') {
                return $this->validation([
                    'from' => ['from dan to wajib diisi bersamaan.'],
                    'to'   => ['from dan to wajib diisi bersamaan.'],
                ]);
            }

            $errors = [];

            if (! YaumiyahRules::isDate($from)) {
                $errors['from'] = ['from harus berformat YYYY-MM-DD.'];
            }

            if (! YaumiyahRules::isDate($to)) {
                $errors['to'] = ['to harus berformat YYYY-MM-DD.'];
            }

            if ($errors === [] && $from > $to) {
                $errors['to'] = ['to harus sama dengan atau sesudah from.'];
            }

            if ($errors === [] && TimeService::diffDays($from, $to) > 366) {
                $errors['to'] = ['Rentang tanggal maksimal 366 hari.'];
            }

            if ($errors !== []) {
                return $this->validation($errors);
            }
        }

        $logs = $this->db->table('yaumiyah_daily_logs')
            ->where('user_id', $userId)
            ->where('log_date >=', $from)
            ->where('log_date <=', $to)
            ->get()
            ->getResultArray();

        $logByDate = [];

        foreach ($logs as $row) {
            $logByDate[(string) $row['log_date']] = $row;
        }

        $entries = $this->db->table('tilawah_entries')
            ->where('user_id', $userId)
            ->where('deleted_at IS NULL', null, false)
            ->where('log_date >=', $from)
            ->where('log_date <=', $to)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $entriesByDate = [];

        foreach ($entries as $entry) {
            $entriesByDate[(string) $entry['log_date']][] = [
                'id'         => (int) $entry['id'],
                'pages'      => (int) $entry['pages'],
                'source'     => (string) $entry['source'],
                'created_at' => (string) $entry['created_at'],
            ];
        }

        $items = [];

        for ($d = $from; $d <= $to; $d = TimeService::addDays($d, 1)) {
            $membership = $this->calc->membershipOn($userId, $d);
            $groupId    = $membership === null ? null : (int) $membership['group_id'];
            $timezone   = $groupId === null
                ? (string) config('Auth')->defaultTimezone
                : $this->calc->groupTimezone($groupId);
            $today = TimeService::today($timezone);
            $row   = $logByDate[$d] ?? null;

            $isHalangan  = $this->calc->isHalanganOn($userId, $d);
            $excluded    = [];
            $tilawahList = $entriesByDate[$d] ?? [];

            if ($isHalangan) {
                $cycle        = $groupId === null ? null : $this->calc->cycles()->findCycleForDate($groupId, $d);
                $settingDate  = $cycle === null ? $d : (string) $cycle['start_date'];
                $exclTilawah  = $this->calc->excludesTilawah($settingDate);
                $exclMatsurat = $this->calc->excludesMatsurat($settingDate);

                foreach (YaumiyahRules::COMPONENTS as $component) {
                    if (YaumiyahRules::isExcluded($component, $exclTilawah, $exclMatsurat)) {
                        $excluded[] = $component;
                    }
                }
            }

            $item = $row === null
                ? $this->emptyLog($d)
                : $this->presentLog($row);

            $item['group_id_snapshot'] = $row !== null ? (int) $row['group_id_snapshot'] : $groupId;
            $item['tilawah_pages']     = array_sum(array_column($tilawahList, 'pages'));
            $item['tilawah_entries']   = $tilawahList;
            $item['editable']          = $membership !== null
                && $d <= $today
                && $today <= TimeService::addDays($d, 1);
            $item['is_halangan']        = $isHalangan;
            $item['excluded_components'] = $excluded;

            $items[] = $item;
        }

        return [
            'ok'   => true,
            'data' => $items,
            'meta' => ['from' => $from, 'to' => $to],
        ];
    }

    /**
     * PATCH /yaumiyah/logs/{date} (FR-YMY-09, BR-05, BR-06).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function patchLog(array $actor, string $date, array $payload): array
    {
        $guard = $this->calc->guardParticipantActor($actor);

        if ($guard !== null) {
            return $guard;
        }

        if (! YaumiyahRules::isDate($date)) {
            return $this->validation(['log_date' => ['Tanggal harus berformat YYYY-MM-DD.']]);
        }

        $allowed = array_merge(['row_version'], YaumiyahRules::LOG_COMPONENTS);
        $errors  = [];
        $changes = [];

        foreach ($payload as $key => $value) {
            if (! in_array((string) $key, $allowed, true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];

                continue;
            }

            if ($key === 'row_version') {
                continue;
            }

            $parsed = $this->parseLogValue((string) $key, $value);

            if (! $parsed['valid']) {
                $errors[(string) $key] = [$parsed['message']];

                continue;
            }

            $changes[(string) $key] = $parsed['value'];
        }

        $version = null;

        if (! array_key_exists('row_version', $payload)) {
            $errors['row_version'] = ['row_version wajib dikirim.'];
        } else {
            $version = $this->parseNonNegativeInt($payload['row_version']);

            if ($version === null) {
                $errors['row_version'] = ['row_version harus bilangan bulat 0 atau lebih.'];
            }
        }

        if ($errors !== []) {
            return $this->validation($errors);
        }

        $userId = (int) $actor['id'];
        $target = $this->writableContext($userId, $date);

        if (! $target['ok']) {
            return $target;
        }

        $groupId = (int) $target['group_id'];
        $cycle   = $target['cycle'];

        if ($this->calc->isHalanganOn($userId, $date)) {
            $exclTilawah  = $this->calc->excludesTilawah((string) $cycle['start_date']);
            $exclMatsurat = $this->calc->excludesMatsurat((string) $cycle['start_date']);
            $halanganErrors = [];

            foreach (array_keys($changes) as $component) {
                if (YaumiyahRules::isExcluded($component, $exclTilawah, $exclMatsurat)) {
                    $halanganErrors[$component] = ['Komponen dikecualikan pada tanggal halangan.'];
                }
            }

            if ($halanganErrors !== []) {
                return [
                    'ok'      => false,
                    'error'   => 'HALANGAN_COMPONENT_EXCLUDED',
                    'status'  => 422,
                    'message' => 'Komponen ini tidak dapat diisi pada tanggal halangan.',
                    'fields'  => $halanganErrors,
                ];
            }
        }

        $existing = $this->findLog($userId, $date);
        $currentVersion = $existing === null ? 0 : (int) $existing['row_version'];

        if ($version !== $currentVersion) {
            return $this->conflict($date, $existing);
        }

        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            if ($existing === null) {
                $row = [
                    'user_id'           => $userId,
                    'log_date'          => $date,
                    'group_id_snapshot' => $groupId,
                    'row_version'       => 1,
                    'created_at'        => $stamp,
                    'updated_at'        => $stamp,
                ];

                foreach (YaumiyahRules::LOG_COMPONENTS as $component) {
                    $row[$component] = array_key_exists($component, $changes) ? $changes[$component] : null;
                }

                $this->db->table('yaumiyah_daily_logs')->insert($row);
                $id = (int) $this->db->insertID();
            } else {
                $id     = (int) $existing['id'];
                $update = ['row_version' => $currentVersion + 1, 'updated_at' => $stamp];

                foreach ($changes as $component => $value) {
                    $update[$component] = $value;
                }

                $this->db->table('yaumiyah_daily_logs')
                    ->where('id', $id)
                    ->where('row_version', $currentVersion)
                    ->update($update);

                if ($this->db->affectedRows() < 1) {
                    $this->db->transRollback();
                    $fresh = $this->findLog($userId, $date);

                    return $this->conflict($date, $fresh);
                }
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            // Balapan dua permintaan pertama untuk tanggal yang sama: baris
            // sudah dibuat oleh permintaan lain. Jawab 409 dengan data segar,
            // bukan 500 karena pelanggaran unique index.
            if ($existing === null) {
                $raced = $this->findLog($userId, $date);

                if ($raced !== null) {
                    return $this->conflict($date, $raced);
                }
            }

            throw $e;
        }

        $fresh = $this->findLog($userId, $date);

        return ['ok' => true, 'data' => $this->presentLog($fresh)];
    }

    /**
     * POST /yaumiyah/tilawah (FR-YMY-09, FR-QRN-07).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, replay?: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function addTilawah(array $actor, array $payload): array
    {
        $guard = $this->calc->guardParticipantActor($actor);

        if ($guard !== null) {
            return $guard;
        }

        $errors = [];
        $allowed = ['log_date', 'pages', 'source', 'idempotency_key'];

        foreach (array_keys($payload) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }

        $date = isset($payload['log_date']) ? (string) $payload['log_date'] : '';

        if (! YaumiyahRules::isDate($date)) {
            $errors['log_date'] = ['log_date harus berformat YYYY-MM-DD.'];
        }

        $pages = array_key_exists('pages', $payload)
            ? $this->parseNonNegativeInt($payload['pages'])
            : null;

        if ($pages === null) {
            $errors['pages'] = ['pages harus bilangan bulat 0 atau lebih.'];
        }

        $source = 'mushaf';

        if (array_key_exists('source', $payload) && $payload['source'] !== null && $payload['source'] !== '') {
            $candidate = $payload['source'];

            if (! is_string($candidate) || ! in_array($candidate, ['mushaf', 'quran', 'matsurat'], true)) {
                $errors['source'] = ['source harus mushaf, quran, atau matsurat.'];
            } else {
                $source = $candidate;
            }
        }

        $key = isset($payload['idempotency_key']) ? $payload['idempotency_key'] : null;

        if (! is_string($key) || preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $key) !== 1) {
            $errors['idempotency_key'] = ['idempotency_key wajib diisi, 1-64 karakter huruf, angka, titik, garis bawah, titik dua, atau tanda hubung.'];
        }

        if ($errors !== []) {
            return $this->validation($errors);
        }

        $userId = (int) $actor['id'];

        // Idempotensi diperiksa lebih dulu: kiriman ulang tidak menggandakan
        // walaupun kunci waktu sudah bergeser. Entri yang sudah dihapus lunak
        // tidak boleh dianggap replay (kuncinya tetap terpakai).
        $existing = $this->findEntryByKey($userId, (string) $key);

        if ($existing !== null) {
            return $this->resolveExistingKey($existing, $userId, $date, $pages, $source);
        }

        $target = $this->writableContext($userId, $date);

        if (! $target['ok']) {
            return $target;
        }

        $groupId  = (int) $target['group_id'];
        $cycle    = $target['cycle'];
        $maxPages = $this->calc->mushafTotalPages($date);

        if ($maxPages === null) {
            return $this->validation(['pages' => ['Jumlah halaman mushaf belum diatur.']]);
        }

        if ($pages < 0 || $pages > $maxPages) {
            return $this->validation([
                'pages' => [sprintf('pages harus 0 sampai %d halaman per hari.', $maxPages)],
            ]);
        }

        if ($this->calc->isHalanganOn($userId, $date)
            && $this->calc->excludesTilawah((string) $cycle['start_date'])) {
            return [
                'ok'      => false,
                'error'   => 'HALANGAN_COMPONENT_EXCLUDED',
                'status'  => 422,
                'message' => 'Komponen tilawah dikecualikan pada tanggal halangan.',
                'fields'  => ['tilawah' => ['Komponen dikecualikan pada tanggal halangan.']],
            ];
        }

        $stamp = TimeService::toStorage(TimeService::now());

        // Batas total halaman harian diperiksa ulang di dalam transaksi
        // sesudah baris user dikunci, supaya dua permintaan bersamaan tidak
        // dapat sama-sama lolos dan melebihi batas.
        $this->db->transBegin();

        try {
            $this->lockUserRow($userId);

            $existingDuringTx = $this->findEntryByKey($userId, (string) $key);

            if ($existingDuringTx !== null) {
                $this->db->transRollback();

                return $this->resolveExistingKey($existingDuringTx, $userId, $date, $pages, $source);
            }

            $dailyTotal = $this->dailyTilawahTotal($userId, $date);

            if ($dailyTotal + $pages > $maxPages) {
                $this->db->transRollback();

                return $this->validation([
                    'pages' => [sprintf('Total tilawah harian melebihi %d halaman.', $maxPages)],
                ]);
            }

            $this->db->table('tilawah_entries')->insert([
                'user_id'           => $userId,
                'log_date'          => $date,
                'group_id_snapshot' => $groupId,
                'pages'             => $pages,
                'source'            => $source,
                'idempotency_key'   => (string) $key,
                'deleted_at'        => null,
                'created_at'        => $stamp,
                'updated_at'        => $stamp,
            ]);
            $id = (int) $this->db->insertID();

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            // Balapan dua permintaan dengan kunci sama: kembalikan yang pertama.
            $race = $this->findEntryByKey($userId, (string) $key);

            if ($race !== null) {
                return $this->resolveExistingKey($race, $userId, $date, $pages, $source);
            }

            throw $e;
        }

        $entry = $this->db->table('tilawah_entries')->where('id', $id)->get()->getRowArray();
        $data  = $this->presentEntry($entry);
        $data['daily_total_pages'] = $this->dailyTilawahTotal($userId, $date);
        $data['replay'] = false;

        return ['ok' => true, 'replay' => false, 'data' => $data, 'status' => 201];
    }

    /**
     * DELETE /yaumiyah/tilawah/{id} (FR-YMY-09, BR-06; UAT-22).
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, data?: array<string, mixed>}
     */
    public function deleteTilawah(array $actor, int $id): array
    {
        $guard = $this->calc->guardParticipantActor($actor);

        if ($guard !== null) {
            return $guard;
        }

        $userId = (int) $actor['id'];
        $entry  = $this->db->table('tilawah_entries')
            ->where('id', $id)
            ->where('user_id', $userId)
            ->where('deleted_at IS NULL', null, false)
            ->get()
            ->getRowArray();

        if ($entry === null) {
            return ['ok' => false, 'error' => 'NOT_FOUND', 'status' => 404, 'message' => 'Sumber daya tidak ditemukan.'];
        }

        $date   = (string) $entry['log_date'];
        $ctx    = $this->calc->writeContext($userId, $date);
        $today  = $ctx['today'];

        if ($date > $today) {
            return [
                'ok'      => false,
                'error'   => 'FUTURE_DATE',
                'status'  => 422,
                'message' => 'Tanggal di masa depan tidak dapat diubah.',
                'fields'  => ['log_date' => ['Tanggal belum berjalan.']],
            ];
        }

        if ($today > TimeService::addDays($date, 1)) {
            return [
                'ok'      => false,
                'error'   => 'LOG_LOCKED',
                'status'  => 403,
                'message' => 'Log sudah terkunci (hanya hari ini dan kemarin).',
            ];
        }

        $stamp = TimeService::toStorage(TimeService::now());

        $this->db->table('tilawah_entries')
            ->where('id', $id)
            ->update(['deleted_at' => $stamp, 'updated_at' => $stamp]);

        return [
            'ok'   => true,
            'data' => [
                'id'       => $id,
                'log_date' => $date,
                'deleted'  => true,
            ],
        ];
    }

    /**
     * @param mixed $raw
     */
    private function parseNonNegativeInt($raw): ?int
    {
        if (is_int($raw) && $raw >= 0) {
            return $raw;
        }

        if (is_string($raw) && preg_match('/^\d+$/', $raw) === 1) {
            return (int) $raw;
        }

        return null;
    }

    /**
     * @param mixed $raw
     *
     * @return array{valid: bool, value: int|null, message: string}
     */
    private function parseLogValue(string $component, $raw): array
    {
        if ($raw === null) {
            return ['valid' => true, 'value' => null, 'message' => ''];
        }

        if ($component === 'jamaah') {
            $value = $this->parseNonNegativeInt($raw);

            if ($value === null || $value > 5) {
                return ['valid' => false, 'value' => null, 'message' => 'jamaah harus bilangan bulat 0 sampai 5.'];
            }

            return ['valid' => true, 'value' => $value, 'message' => ''];
        }

        // qiyam, dhuha, rawatib, matsurat_am, matsurat_pm, fasting: 0/1 atau boolean.
        if (is_bool($raw)) {
            return ['valid' => true, 'value' => $raw ? 1 : 0, 'message' => ''];
        }

        if (is_int($raw) && ($raw === 0 || $raw === 1)) {
            return ['valid' => true, 'value' => $raw, 'message' => ''];
        }

        if (is_string($raw) && ($raw === '0' || $raw === '1')) {
            return ['valid' => true, 'value' => (int) $raw, 'message' => ''];
        }

        return ['valid' => false, 'value' => null, 'message' => $component . ' harus 0 atau 1.'];
    }

    /**
     * @return array{ok: true, group_id: int, cycle: array<string, mixed>, today: string}|array{ok: false, error: string, status: int, message: string, fields?: array<string, list<string>>}
     */
    private function writableContext(int $userId, string $date): array
    {
        if (! YaumiyahRules::isDate($date)) {
            return $this->validation(['log_date' => ['Tanggal harus berformat YYYY-MM-DD.']]) + ['ok' => false];
        }

        $ctx   = $this->calc->writeContext($userId, $date);
        $today = $ctx['today'];

        if ($date > $today) {
            return [
                'ok'      => false,
                'error'   => 'FUTURE_DATE',
                'status'  => 422,
                'message' => 'Tanggal di masa depan tidak dapat diisi.',
                'fields'  => ['log_date' => ['Tanggal belum berjalan.']],
            ];
        }

        if ($today > TimeService::addDays($date, 1)) {
            return [
                'ok'      => false,
                'error'   => 'LOG_LOCKED',
                'status'  => 403,
                'message' => 'Log sudah terkunci (hanya hari ini dan kemarin).',
            ];
        }

        $membership = $this->calc->membershipOn($userId, $date);

        if ($membership === null) {
            return [
                'ok'      => false,
                'error'   => 'NOT_PARTICIPANT',
                'status'  => 422,
                'message' => 'Akun bukan peserta aktif pada tanggal tersebut.',
                'fields'  => ['log_date' => ['Tidak ada keanggotaan aktif pada tanggal ini.']],
            ];
        }

        $groupId = (int) $membership['group_id'];
        $cycle   = $this->calc->cycles()->ensureCycleForDate($groupId, $date);

        return ['ok' => true, 'group_id' => $groupId, 'cycle' => $cycle, 'today' => $today];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLog(int $userId, string $date): ?array
    {
        return $this->db->table('yaumiyah_daily_logs')
            ->where('user_id', $userId)
            ->where('log_date', $date)
            ->get()
            ->getRowArray();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findEntryByKey(int $userId, string $key): ?array
    {
        return $this->db->table('tilawah_entries')
            ->where('user_id', $userId)
            ->where('idempotency_key', $key)
            ->get()
            ->getRowArray();
    }

    /**
     * Tanggapi kunci idempotensi yang sudah ada: entri aktif dengan isi sama
     * = replay 200; entri terhapus lunak atau isi berbeda = 409.
     *
     * @param array<string, mixed> $existing
     *
     * @return array{ok: bool, replay?: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    private function resolveExistingKey(array $existing, int $userId, string $date, int $pages, string $source): array
    {
        if ($existing['deleted_at'] !== null) {
            return [
                'ok'      => false,
                'error'   => 'IDEMPOTENCY_CONFLICT',
                'status'  => 409,
                'message' => 'idempotency_key sudah dipakai untuk entri yang telah dihapus.',
                'fields'  => ['idempotency_key' => ['Kunci sudah dipakai untuk entri yang telah dihapus.']],
            ];
        }

        if ((string) $existing['log_date'] === $date
            && (int) $existing['pages'] === $pages
            && (string) $existing['source'] === $source) {
            $data = $this->presentEntry($existing);
            $data['daily_total_pages'] = $this->dailyTilawahTotal($userId, $date);
            $data['replay'] = true;

            return ['ok' => true, 'replay' => true, 'data' => $data, 'status' => 200];
        }

        return [
            'ok'      => false,
            'error'   => 'IDEMPOTENCY_CONFLICT',
            'status'  => 409,
            'message' => 'idempotency_key sudah dipakai untuk entri lain.',
            'fields'  => ['idempotency_key' => ['Kunci sudah dipakai dengan isi berbeda.']],
        ];
    }

    /**
     * Kunci baris pengguna di dalam transaksi (MySQL: FOR UPDATE; SQLite:
     * tulis kosong untuk mengambil kunci basis data).
     */
    private function lockUserRow(int $userId): void
    {
        $driver = strtolower((string) $this->db->DBDriver);

        if (str_contains($driver, 'sqlite')) {
            $this->db->query('UPDATE users SET updated_at = updated_at WHERE id = ?', [$userId]);

            return;
        }

        $this->db->query('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
    }

    private function dailyTilawahTotal(int $userId, string $date): int
    {
        $row = $this->db->table('tilawah_entries')
            ->select('SUM(pages) AS total_pages')
            ->where('user_id', $userId)
            ->where('log_date', $date)
            ->where('deleted_at IS NULL', null, false)
            ->get()
            ->getRowArray();

        return (int) ($row['total_pages'] ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyLog(string $date): array
    {
        return [
            'log_date'     => $date,
            'row_version'  => 0,
            'jamaah'       => null,
            'qiyam'        => null,
            'dhuha'        => null,
            'rawatib'      => null,
            'matsurat_am'  => null,
            'matsurat_pm'  => null,
            'fasting'      => null,
        ];
    }

    /**
     * @param array<string, mixed>|null $row
     *
     * @return array<string, mixed>
     */
    private function presentLog(?array $row): array
    {
        if ($row === null) {
            return $this->emptyLog('');
        }

        return [
            'log_date'          => (string) $row['log_date'],
            'row_version'       => (int) $row['row_version'],
            'group_id_snapshot' => (int) $row['group_id_snapshot'],
            'jamaah'            => $row['jamaah'] === null ? null : (int) $row['jamaah'],
            'qiyam'             => $row['qiyam'] === null ? null : (int) $row['qiyam'],
            'dhuha'             => $row['dhuha'] === null ? null : (int) $row['dhuha'],
            'rawatib'           => $row['rawatib'] === null ? null : (int) $row['rawatib'],
            'matsurat_am'       => $row['matsurat_am'] === null ? null : (bool) $row['matsurat_am'],
            'matsurat_pm'       => $row['matsurat_pm'] === null ? null : (bool) $row['matsurat_pm'],
            'fasting'           => $row['fasting'] === null ? null : (int) $row['fasting'],
            'created_at'        => $row['created_at'],
            'updated_at'        => $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed>|null $row
     *
     * @return array{ok: false, error: string, status: int, message: string, data: array<string, mixed>}
     */
    private function conflict(string $date, ?array $row): array
    {
        $data = $row === null ? $this->emptyLog($date) : $this->presentLog($row);
        unset($data['created_at'], $data['updated_at'], $data['group_id_snapshot']);

        return [
            'ok'      => false,
            'error'   => 'VERSION_CONFLICT',
            'status'  => 409,
            'message' => 'Data sudah diubah di perangkat lain. Muat ulang lalu simpan lagi.',
            'data'    => $data,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentEntry(array $row): array
    {
        return [
            'id'                => (int) $row['id'],
            'log_date'          => (string) $row['log_date'],
            'group_id_snapshot' => (int) $row['group_id_snapshot'],
            'pages'             => (int) $row['pages'],
            'source'            => (string) $row['source'],
            'created_at'        => (string) $row['created_at'],
            'deleted'           => $row['deleted_at'] !== null,
        ];
    }

    /**
     * @param array<string, list<string>> $fields
     *
     * @return array{ok: false, error: string, status: int, message: string, fields: array<string, list<string>>}
     */
    private function validation(array $fields): array
    {
        return [
            'ok'      => false,
            'error'   => 'VALIDATION_ERROR',
            'status'  => 422,
            'message' => 'Data tidak valid.',
            'fields'  => $fields,
        ];
    }

    /**
     * @return array{ok: false, error: string, status: int, message: string}
     */
    private function notParticipant(): array
    {
        return [
            'ok'      => false,
            'error'   => 'NOT_PARTICIPANT',
            'status'  => 422,
            'message' => 'Akun belum menjadi peserta aktif pada kelompok.',
        ];
    }
}
