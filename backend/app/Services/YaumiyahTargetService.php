<?php

namespace App\Services;

use App\Libraries\TimeService;
use App\Libraries\YaumiyahRules;
use CodeIgniter\Database\BaseConnection;

/**
 * Target yaumiyah berversi per siklus (FR-YMY-04, FR-YMY-08; BR-05, BR-16).
 *
 * Target pertama berlaku pada siklus berjalan; perubahan berikutnya disimpan
 * dengan effective_cycle_start = awal siklus berikutnya sehingga laporan
 * siklus lama tidak berubah.
 */
final class YaumiyahTargetService
{
    private YaumiyahCalculator $calc;

    public function __construct(?BaseConnection $db = null, ?YaumiyahCalculator $calc = null)
    {
        $this->calc = $calc ?? new YaumiyahCalculator($db);
    }

    /**
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function get(array $actor): array
    {
        $guard = $this->calc->guardParticipantActor($actor);

        if ($guard !== null) {
            return $guard;
        }

        $context = $this->calc->currentContext((int) $actor['id']);

        if ($context === null) {
            return $this->notParticipant();
        }

        return ['ok' => true, 'data' => $this->present($actor, $context)];
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array{ok: bool, error?: string, status?: int, message?: string, fields?: array<string, list<string>>, data?: array<string, mixed>}
     */
    public function update(array $actor, array $payload): array
    {
        $guard = $this->calc->guardParticipantActor($actor);

        if ($guard !== null) {
            return $guard;
        }

        $context = $this->calc->currentContext((int) $actor['id']);

        if ($context === null) {
            return $this->notParticipant();
        }

        $input = $payload;

        // Terima juga bentuk { "targets": { ... } }.
        if (array_key_exists('targets', $input)) {
            $unexpected = array_diff(array_keys($input), ['targets']);

            if ($unexpected !== []) {
                return $this->validation(['targets' => ['Hanya field targets yang boleh dikirim.']]);
            }

            if (! is_array($input['targets'])) {
                return $this->validation(['targets' => ['targets harus berupa objek komponen => nilai.']]);
            }

            $input = $input['targets'];
        }

        if ($input === []) {
            return $this->validation(['targets' => ['Minimal satu target diisi.']]);
        }

        $errors = [];
        $values = [];
        $allowed = YaumiyahRules::TARGET_COMPONENTS;

        foreach ($input as $component => $raw) {
            $component = (string) $component;

            if ($component === 'jamaah') {
                $errors['jamaah'] = ['Target jamaah tetap 5 per hari.'];

                continue;
            }

            if (! in_array($component, $allowed, true)) {
                $errors[$component] = ['Komponen tidak dikenal.'];

                continue;
            }

            $value = $this->parseInteger($raw);

            if ($value === null) {
                $errors[$component] = ['Target harus bilangan bulat 0 atau lebih.'];

                continue;
            }

            if ($component === 'tilawah') {
                $max = 65535;
                $pages = $this->calc->mushafTotalPages((string) $context['cycle']['start_date']);

                if ($pages !== null) {
                    $max = $pages * 7;
                }

                if ($value < 0 || $value > $max) {
                    $errors['tilawah'] = [sprintf('Target tilawah harus 0 sampai %d halaman per minggu.', $max)];

                    continue;
                }
            } elseif ($value < 0 || $value > 7) {
                $errors[$component] = ['Target harus 0 sampai 7 per minggu.'];

                continue;
            }

            $values[$component] = $value;
        }

        if ($errors !== []) {
            return $this->validation($errors);
        }

        $db        = $this->calc->db();
        $userId    = (int) $actor['id'];
        $cycleId   = (int) $context['cycle']['id'];
        $cycleStart = (string) $context['cycle']['start_date'];
        $nextStart = TimeService::addDays((string) $context['cycle']['end_date'], 1);
        $stamp     = TimeService::toStorage(TimeService::now());
        $effective = [];

        $db->transBegin();

        try {
            foreach ($values as $component => $value) {
                $hasExisting = $db->table('yaumiyah_targets')
                    ->where('user_id', $userId)
                    ->where('component', $component)
                    ->countAllResults() > 0;

                $effectiveStart = $hasExisting ? $nextStart : $cycleStart;
                $effective[$component] = $effectiveStart;

                $row = $db->table('yaumiyah_targets')
                    ->where('user_id', $userId)
                    ->where('component', $component)
                    ->where('effective_cycle_start', $effectiveStart)
                    ->get()
                    ->getRowArray();

                if ($row !== null) {
                    $db->table('yaumiyah_targets')
                        ->where('id', (int) $row['id'])
                        ->update(['value' => $value, 'updated_at' => $stamp]);
                } else {
                    $db->table('yaumiyah_targets')->insert([
                        'user_id'                => $userId,
                        'component'              => $component,
                        'value'                  => $value,
                        'effective_cycle_start'  => $effectiveStart,
                        'created_at'             => $stamp,
                        'updated_at'             => $stamp,
                    ]);
                }
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();

            throw $e;
        }

        $data              = $this->present($actor, $context);
        $data['applied']   = array_map(static fn (string $date): array => ['effective_cycle_start' => $date], $effective);
        $data['cycle']     = $this->presentCycle($context['cycle']);

        return ['ok' => true, 'data' => $data];
    }

    /**
     * @param array<string, mixed> $actor
     * @param array{group_id: int, timezone: string, today: string, cycle: array<string, mixed>} $context
     *
     * @return array<string, mixed>
     */
    private function present(array $actor, array $context): array
    {
        $userId   = (int) $actor['id'];
        $cycle    = $context['cycle'];
        $start    = (string) $cycle['start_date'];
        $targets  = [];

        foreach (YaumiyahRules::COMPONENTS as $component) {
            $targets[$component] = $this->calc->targetForCycle($userId, $component, $start);
        }

        return [
            'group_id'         => (int) $context['group_id'],
            'cycle'            => $this->presentCycle($cycle),
            'next_cycle_start' => TimeService::addDays((string) $cycle['end_date'], 1),
            'targets'          => $targets,
        ];
    }

    /**
     * @param array<string, mixed> $cycle
     *
     * @return array<string, mixed>
     */
    private function presentCycle(array $cycle): array
    {
        return [
            'id'            => (int) $cycle['id'],
            'group_id'      => (int) $cycle['group_id'],
            'start_date'    => (string) $cycle['start_date'],
            'end_date'      => (string) $cycle['end_date'],
            'is_transition' => (bool) $cycle['is_transition'],
        ];
    }

    private function parseInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $fields
     *
     * @return array{ok: bool, error: string, status: int, message: string, fields: array<string, list<string>>}
     */
    private function validation(array $fields): array
    {
        return [
            'ok'      => false,
            'error'   => 'VALIDATION_ERROR',
            'status'  => 422,
            'message' => 'Data target tidak valid.',
            'fields'  => $fields,
        ];
    }

    /**
     * @return array{ok: bool, error: string, status: int, message: string}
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
