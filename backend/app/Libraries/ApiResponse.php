<?php

namespace App\Libraries;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Uniform REST envelope for /api/v1 (PRD Bab 9).
 *
 * Success: { "data": ..., "meta": ... }
 * Failure: { "code": "...", "message": "...", "fields": {}, "request_id": "..." }
 */
final class ApiResponse
{
    /**
     * @param mixed                $data
     * @param array<string, mixed> $meta
     */
    public static function ok(ResponseInterface $response, $data = null, array $meta = [], int $status = 200): ResponseInterface
    {
        $payload = ['data' => $data];

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return $response->setStatusCode($status)->setJSON($payload);
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    public static function error(
        ResponseInterface $response,
        string $code,
        string $message,
        int $status = 400,
        array $fields = [],
        ?string $requestId = null,
        ?array $data = null
    ): ResponseInterface {
        $payload = [
            'code'       => $code,
            'message'    => $message,
            'fields'     => $fields === [] ? new \stdClass() : $fields,
            'request_id' => $requestId ?? self::requestId(),
        ];

        // Some errors must carry fresh state so the client can recover
        // (e.g. 409 VERSION_CONFLICT returns the current row).
        if ($data !== null) {
            $payload['data'] = $data;
        }

        return $response->setStatusCode($status)->setJSON($payload);
    }

    /**
     * Request id echoed in error bodies so a client can quote it in support.
     */
    public static function requestId(): string
    {
        $id = self::$requestId;

        if ($id !== null) {
            return $id;
        }

        return self::$requestId = bin2hex(random_bytes(8));
    }

    public static function setRequestId(string $id): void
    {
        self::$requestId = $id;
    }

    private static ?string $requestId = null;

    /**
     * Pagination meta for list endpoints.
     *
     * @return array<string, int>
     */
    public static function paginationMeta(int $page, int $perPage, int $total): array
    {
        return [
            'page'     => $page,
            'per_page' => $perPage,
            'total'    => $total,
            'pages'    => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
        ];
    }
}
