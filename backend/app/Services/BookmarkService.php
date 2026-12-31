<?php

namespace App\Services;

use App\Libraries\TimeService;
use CodeIgniter\Database\BaseConnection;

/**
 * Bookmark dan terakhir dibaca (FR-QRN-06, FR-AUTH-06, SEC-02).
 *
 * Data selalu terikat ke pemiliknya. Bookmark milik pengguna lain tidak
 * dibedakan dari yang tidak ada: keduanya dibalas 404.
 */
final class BookmarkService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * GET /api/v1/bookmarks
     *
     * @param array<string, mixed> $actor
     *
     * @return array{ok: bool, data: array<string, mixed>, meta: array<string, mixed>}
     */
    public function list(array $actor): array
    {
        $userId = (int) $actor['id'];

        $rows = $this->db->table('user_bookmarks')
            ->where('user_id', $userId)
            ->where('type', 'bookmark')
            ->orderBy('updated_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();

        $bookmarks = array_map(fn (array $row): array => $this->present($row), $rows);

        $lastReadRow = $this->db->table('user_bookmarks')
            ->where('user_id', $userId)
            ->where('type', 'last_read')
            ->orderBy('updated_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();

        return [
            'ok'   => true,
            'data' => [
                'bookmarks' => $bookmarks,
                'last_read' => $lastReadRow === null ? null : $this->present($lastReadRow),
            ],
            'meta' => ['total' => count($bookmarks)],
        ];
    }

    /**
     * POST /api/v1/bookmarks
     *
     * Body: { "surah": 2, "ayah": 255, "note": "..." }
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function store(array $actor, array $payload): array
    {
        $errors = [];
        $this->rejectUnknown($payload, ['surah', 'ayah', 'note'], $errors);

        $surah = $this->positiveInt($payload['surah'] ?? null, 1);
        $ayah  = $this->positiveInt($payload['ayah'] ?? null, 1);

        if ($surah === null || $surah > 114) {
            $errors['surah'] = ['surah harus bilangan bulat 1-114.'];
        }

        if ($ayah === null || $ayah > 286) {
            $errors['ayah'] = ['ayah harus bilangan bulat 1-286.'];
        }

        $note = null;
        $notePresent = array_key_exists('note', $payload);

        if ($notePresent && $payload['note'] !== null) {
            if (! is_string($payload['note'])) {
                $errors['note'] = ['note harus berupa teks.'];
            } else {
                $trimmed = trim($payload['note']);

                if (mb_strlen($trimmed) > 255) {
                    $errors['note'] = ['note maksimal 255 karakter.'];
                } else {
                    $note = $trimmed === '' ? null : $trimmed;
                }
            }
        }

        if ($errors !== []) {
            return $this->validation($errors);
        }

        $ayahRow = $this->findAyah((int) $surah, (int) $ayah);

        if ($ayahRow === null) {
            return [
                'ok'      => false,
                'error'   => 'AYAH_NOT_FOUND',
                'status'  => 404,
                'message' => 'Ayat tidak ditemukan.',
            ];
        }

        $userId = (int) $actor['id'];
        $now    = TimeService::toStorage(TimeService::now());

        $existing = $this->db->table('user_bookmarks')
            ->where('user_id', $userId)
            ->where('ayah_id', (int) $ayahRow['id'])
            ->where('type', 'bookmark')
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            $update = ['updated_at' => $now];

            if ($notePresent) {
                $update['note'] = $note;
            }

            $this->db->table('user_bookmarks')->where('id', (int) $existing['id'])->update($update);
            $row = $this->db->table('user_bookmarks')->where('id', (int) $existing['id'])->get()->getRowArray();

            return [
                'ok'   => true,
                'data' => $this->present((array) $row),
                'meta' => ['created' => false, 'replayed' => true],
                'status' => 200,
            ];
        }

        $this->db->table('user_bookmarks')->insert([
            'user_id'    => $userId,
            'ayah_id'    => (int) $ayahRow['id'],
            'type'       => 'bookmark',
            'surah'      => (int) $surah,
            'ayah'       => (int) $ayah,
            'note'       => $note,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id  = (int) $this->db->insertID();
        $row = $this->db->table('user_bookmarks')->where('id', $id)->get()->getRowArray();

        return [
            'ok'   => true,
            'data' => $this->present((array) $row),
            'meta' => ['created' => true, 'replayed' => false],
            'status' => 201,
        ];
    }

    /**
     * DELETE /api/v1/bookmarks/{id}
     *
     * @param array<string, mixed> $actor
     *
     * @return array<string, mixed>
     */
    public function destroy(array $actor, int $id): array
    {
        $row = $this->db->table('user_bookmarks')
            ->where('id', $id)
            ->where('user_id', (int) $actor['id'])
            ->get()
            ->getRowArray();

        if ($row === null) {
            return [
                'ok'      => false,
                'error'   => 'NOT_FOUND',
                'status'  => 404,
                'message' => 'Bookmark tidak ditemukan.',
            ];
        }

        $this->db->table('user_bookmarks')->where('id', $id)->delete();

        return [
            'ok'   => true,
            'data' => ['id' => $id, 'deleted' => true],
        ];
    }

    /**
     * PUT /api/v1/bookmarks/last-read
     *
     * Body: { "surah": 2, "ayah": 255 }
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function lastRead(array $actor, array $payload): array
    {
        $errors = [];
        $this->rejectUnknown($payload, ['surah', 'ayah'], $errors);

        $surah = $this->positiveInt($payload['surah'] ?? null, 1);
        $ayah  = $this->positiveInt($payload['ayah'] ?? null, 1);

        if ($surah === null || $surah > 114) {
            $errors['surah'] = ['surah harus bilangan bulat 1-114.'];
        }

        if ($ayah === null || $ayah > 286) {
            $errors['ayah'] = ['ayah harus bilangan bulat 1-286.'];
        }

        if ($errors !== []) {
            return $this->validation($errors);
        }

        $ayahRow = $this->findAyah((int) $surah, (int) $ayah);

        if ($ayahRow === null) {
            return [
                'ok'      => false,
                'error'   => 'AYAH_NOT_FOUND',
                'status'  => 404,
                'message' => 'Ayat tidak ditemukan.',
            ];
        }

        $userId = (int) $actor['id'];
        $now    = TimeService::toStorage(TimeService::now());

        $existing = $this->db->table('user_bookmarks')
            ->where('user_id', $userId)
            ->where('type', 'last_read')
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            $this->db->table('user_bookmarks')->where('id', (int) $existing['id'])->update([
                'ayah_id'    => (int) $ayahRow['id'],
                'surah'      => (int) $surah,
                'ayah'       => (int) $ayah,
                'updated_at' => $now,
            ]);
            $id = (int) $existing['id'];
        } else {
            $this->db->table('user_bookmarks')->insert([
                'user_id'    => $userId,
                'ayah_id'    => (int) $ayahRow['id'],
                'type'       => 'last_read',
                'surah'      => (int) $surah,
                'ayah'       => (int) $ayah,
                'note'       => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $id = (int) $this->db->insertID();
        }

        $row = $this->db->table('user_bookmarks')->where('id', $id)->get()->getRowArray();

        return [
            'ok'   => true,
            'data' => $this->present((array) $row),
            'meta' => ['synced' => true],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findAyah(int $surah, int $ayah): ?array
    {
        $row = $this->db->table('quran_ayahs')
            ->where('surah', $surah)
            ->where('ayah', $ayah)
            ->get()
            ->getRowArray();

        return $row === null ? null : $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $ayahRow = null;

        if ($row['ayah_id'] !== null) {
            $ayahRow = $this->db->table('quran_ayahs')->where('id', (int) $row['ayah_id'])->get()->getRowArray();
        }

        $surahName = null;

        if ($row['surah'] !== null) {
            $surah = $this->db->table('quran_surahs')->select('name')->where('nomor', (int) $row['surah'])->get()->getRowArray();
            $surahName = $surah === null ? null : (string) $surah['name'];
        }

        return [
            'id'          => (int) $row['id'],
            'type'        => (string) $row['type'],
            'surah'       => $row['surah'] === null ? null : (int) $row['surah'],
            'ayah'        => $row['ayah'] === null ? null : (int) $row['ayah'],
            'surah_name'  => $surahName,
            'note'        => $row['note'] === null ? null : (string) $row['note'],
            'ayah_text'   => $ayahRow === null ? null : [
                'arabic'      => (string) $ayahRow['text_arabic'],
                'translation' => (string) $ayahRow['text_translation'],
            ],
            'created_at'  => (string) $row['created_at'],
            'updated_at'  => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $allowed
     * @param array<string, list<string>> $errors
     */
    private function rejectUnknown(array $payload, array $allowed, array &$errors): void
    {
        foreach (array_keys($payload) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $errors[(string) $key] = ['Field tidak dikenal.'];
            }
        }
    }

    private function positiveInt($value, int $min): ?int
    {
        if (is_int($value)) {
            return $value >= $min ? $value : null;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $parsed = (int) $value;

            return $parsed >= $min ? $parsed : null;
        }

        return null;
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
}
