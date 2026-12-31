<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * BR-03 Siklus dan BR-17 Ganti hari mentoring.
 *
 * Siklus dibuat per kelompok dari mentoring_weekday, tidak bergantung pada
 * sesi. cycle_end selalu hari mentoring; cycle_start = cycle_end - 6, kecuali
 * siklus transisi (BR-17) yang panjangnya 1-14 hari.
 *
 * Semua method memakai tanggal lokal Y-m-d (BR-01). Waktu disimpan UTC, tetapi
 * "hari mentoring" adalah tanggal kalender di zona kelompok.
 */
final class CycleService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Hari mentoring berikutnya pada atau sesudah tanggal tertentu.
     *
     * @param int $weekday 1 (Senin) .. 7 (Minggu), ISO-8601
     */
    public static function nextWeekdayOnOrAfter(string $date, int $weekday): string
    {
        $iso = (int) (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->format('N');
        $delta = ($weekday - $iso + 7) % 7;

        return TimeService::addDays($date, $delta);
    }

    /**
     * Siklus yang memuat tanggal d.
     *
     * @return array<string, mixed>|null
     */
    public function findCycleForDate(int $groupId, string $date): ?array
    {
        $row = $this->db->table('cycles')
            ->where('group_id', $groupId)
            ->where('start_date <=', $date)
            ->where('end_date >=', $date)
            ->orderBy('start_date', 'ASC')
            ->get()
            ->getRowArray();

        return $row === null ? null : $row;
    }

    /**
     * Pastikan kelompok punya siklus yang memuat $date, lalu kembalikan
     * siklusnya. Dibuat sesuai mentoring_weekday kelompok (BR-03).
     *
     * @return array<string, mixed>
     */
    public function ensureCycleForDate(int $groupId, string $date, ?string $now = null): array
    {
        $existing = $this->findCycleForDate($groupId, $date);

        if ($existing !== null) {
            return $existing;
        }

        $group   = $this->group($groupId);
        $weekday = (int) $group['mentoring_weekday'];

        // cycle_end adalah hari mentoring pertama pada atau sesudah $date,
        // kecuali $date sendiri jatuh di hari mentoring.
        $cycleEnd = self::nextWeekdayOnOrAfter($date, $weekday);

        return $this->createCycle($groupId, TimeService::addDays($cycleEnd, -6), $cycleEnd, false, $now);
    }

    /**
     * Buat siklus untuk satu tanggal mentoring tertentu (dipakai saat ganti
     * hari mentoring menggambar ulang siklus mendatang).
     *
     * @return array<string, mixed>
     */
    public function ensureCycleEndingAt(int $groupId, string $cycleEnd, bool $transition = false, ?string $now = null): array
    {
        $existing = $this->db->table('cycles')
            ->where('group_id', $groupId)
            ->where('end_date', $cycleEnd)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return $existing;
        }

        $start = $transition
            ? TimeService::addDays($cycleEnd, -0) // transisi 1 hari: start = end
            : TimeService::addDays($cycleEnd, -6);

        return $this->createCycle($groupId, $start, $cycleEnd, $transition, $now);
    }

    /**
     * @return array<string, mixed>
     */
    private function createCycle(int $groupId, string $start, string $end, bool $transition, ?string $now = null): array
    {
        $stamp = $now ?? TimeService::toStorage(TimeService::now());

        $this->db->table('cycles')->insert([
            'group_id'      => $groupId,
            'start_date'    => $start,
            'end_date'      => $end,
            'is_transition' => $transition ? 1 : 0,
            'created_at'    => $stamp,
            'updated_at'    => $stamp,
        ]);

        return $this->db->table('cycles')->where('id', $this->db->insertID())->get()->getRowArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function group(int $groupId): array
    {
        $row = $this->db->table('groups')->where('id', $groupId)->get()->getRowArray();

        if ($row === null) {
            throw new \RuntimeException('Kelompok tidak ditemukan: ' . $groupId);
        }

        return $row;
    }

    /**
     * BR-17: ganti hari mentoring kelompok.
     *
     * Dalam satu transaksi: siklus berjalan tetap; semua siklus sesudahnya
     * dibuat ulang (satu siklus transisi sepanjang 1-14 hari sampai hari
     * mentoring baru pertama, lalu pola baru); sesi mendatang dipasang ulang
     * menurut planned_date. Laporan Final tidak berubah karena snapshot-nya
     * sudah tersimpan.
     *
     * @return array{changed: bool, cycles_created: int, sessions_moved: int}
     */
    public function changeMentoringWeekday(int $groupId, int $newWeekday, string $today, ?string $now = null): array
    {
        if ($newWeekday < 1 || $newWeekday > 7) {
            throw new \InvalidArgumentException('mentoring_weekday harus 1 sampai 7.');
        }

        $group = $this->group($groupId);

        if ((int) $group['mentoring_weekday'] === $newWeekday) {
            return ['changed' => false, 'cycles_created' => 0, 'sessions_moved' => 0];
        }

        $stamp = $now ?? TimeService::toStorage(TimeService::now());

        $this->db->transBegin();

        try {
            $current = $this->findCycleForDate($groupId, $today);

            // Siklus berjalan tetap. Siklus sesudahnya dibuang dan digambar ulang.
            $cutoff = $current !== null ? (string) $current['start_date'] : $today;

            $future = $this->db->table('cycles')
                ->where('group_id', $groupId)
                ->where('start_date >', $cutoff)
                ->get()
                ->getResultArray();

            $kept = [];

            foreach ($future as $cycle) {
                // Siklus yang punya snapshot Final tidak boleh dibuang: laporan
                // lama harus tetap utuh (BR-18).
                if ($this->cycleHasFinalSnapshot((int) $cycle['id'])) {
                    $kept[] = $cycle;

                    continue;
                }

                $this->db->table('cycles')->where('id', $cycle['id'])->delete();
            }

            $created = 0;

            if ($kept === []) {
                // Satu siklus transisi 1-14 hari: dari hari sesudah siklus
                // berjalan sampai hari mentoring baru yang pertama.
                $anchor = $current !== null
                    ? TimeService::addDays((string) $current['end_date'], 1)
                    : $today;

                $transitionEnd = self::nextWeekdayOnOrAfter($anchor, $newWeekday);

                $this->createCycle($groupId, $anchor, $transitionEnd, $transitionEnd !== $anchor, $stamp);
                $created++;
            }

            // Sesi mendatang dipasang ulang ke siklus menurut planned_date.
            $sessions = $this->db->table('mentoring_sessions')
                ->where('group_id', $groupId)
                ->where('status', 'scheduled')
                ->where('planned_date >=', $today)
                ->get()
                ->getResultArray();

            foreach ($sessions as $session) {
                $cycle = $this->ensureCycleForDate($groupId, (string) $session['planned_date'], $stamp);

                $this->db->table('mentoring_sessions')
                    ->where('id', $session['id'])
                    ->update(['cycle_id' => $cycle['id'], 'updated_at' => $stamp]);
            }

            // Sesi mendatang yang belum terpasang ke siklus mana pun ikut dipasang.
            $orphans = $this->db->table('mentoring_sessions')
                ->where('group_id', $groupId)
                ->where('cycle_id', null)
                ->get()
                ->getResultArray();

            foreach ($orphans as $session) {
                $cycle = $this->ensureCycleForDate($groupId, (string) $session['planned_date'], $stamp);

                $this->db->table('mentoring_sessions')
                    ->where('id', $session['id'])
                    ->update(['cycle_id' => $cycle['id'], 'updated_at' => $stamp]);
            }

            $this->db->table('groups')
                ->where('id', $groupId)
                ->update(['mentoring_weekday' => $newWeekday, 'updated_at' => $stamp]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return [
            'changed'        => true,
            'cycles_created' => $created,
            'sessions_moved' => count($sessions) + count($orphans),
        ];
    }

    private function cycleHasFinalSnapshot(int $cycleId): bool
    {
        // report_snapshots memuat period_start/period_end; siklus "terpakai"
        // bila ada snapshot Final yang periodenya beririsan dengan siklus ini.
        $cycle = $this->db->table('cycles')->where('id', $cycleId)->get()->getRowArray();

        if ($cycle === null) {
            return false;
        }

        return $this->db->table('report_snapshots')
            ->where('group_id', $cycle['group_id'])
            ->where('period_type', 'cycle')
            ->where('period_start <=', $cycle['end_date'])
            ->where('period_end >=', $cycle['start_date'])
            ->where('finalized_at IS NOT NULL')
            ->countAllResults() > 0;
    }

    /**
     * Sesi terikat pada siklus yang memuat tanggal rencana awalnya (BR-03).
     * Jadwal ulang tidak memindahkannya.
     */
    public function cycleIdForPlannedDate(int $groupId, string $plannedDate, ?string $now = null): int
    {
        return (int) $this->ensureCycleForDate($groupId, $plannedDate, $now)['id'];
    }

    /**
     * Daftar siklus dalam rentang, urut waktu.
     *
     * @return list<array<string, mixed>>
     */
    public function listCycles(int $groupId, ?string $from = null, ?string $to = null): array
    {
        $builder = $this->db->table('cycles')->where('group_id', $groupId);

        if ($from !== null) {
            $builder->where('end_date >=', $from);
        }

        if ($to !== null) {
            $builder->where('start_date <=', $to);
        }

        return $builder->orderBy('start_date', 'ASC')->get()->getResultArray();
    }
}
