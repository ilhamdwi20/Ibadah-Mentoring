<?php

namespace App\Controllers\Api\V1;

use App\Controllers\BaseController;
use App\Libraries\ApiResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Shared plumbing for /api/v1 controllers.
 *
 * Subclasses get the authenticated user and token from the request (set by
 * AuthFilter), plus helpers for success/error envelopes.
 */
abstract class BaseApiController extends BaseController
{
    /**
     * The authenticated user row, or null on a public route.
     *
     * @return array<string, mixed>|null
     */
    protected function user(): ?array
    {
        return $this->request->user ?? null;
    }

    /**
     * The authenticated token row, or null on a public route.
     *
     * @return array<string, mixed>|null
     */
    protected function token(): ?array
    {
        return $this->request->authToken ?? null;
    }

    /**
     * @param mixed                $data
     * @param array<string, mixed> $meta
     */
    protected function ok($data = null, array $meta = [], int $status = 200): ResponseInterface
    {
        return ApiResponse::ok($this->response, $data, $meta, $status);
    }

    /**
     * @param array<string, string|list<string>> $fields
     * @param array<string, mixed>|null          $data
     */
    protected function fail(
        string $code,
        string $message,
        int $status,
        array $fields = [],
        ?array $data = null
    ): ResponseInterface {
        return ApiResponse::error($this->response, $code, $message, $status, $fields, null, $data);
    }

    protected function notFound(): ResponseInterface
    {
        return $this->fail('NOT_FOUND', 'Sumber daya tidak ditemukan.', 404);
    }

    /**
     * Convert a service result array (Fase 2-4 style) into an API response.
     *
     * @param array<string, mixed> $result
     */
    protected function respondService(array $result, int $successStatus = 200): ResponseInterface
    {
        if (! ($result['ok'] ?? false)) {
            return $this->fail(
                (string) ($result['error'] ?? 'ERROR'),
                (string) ($result['message'] ?? 'Permintaan tidak dapat diproses.'),
                (int) ($result['status'] ?? 400),
                $result['fields'] ?? [],
                $result['data'] ?? null
            );
        }

        return $this->ok(
            $result['data'] ?? null,
            $result['meta'] ?? [],
            (int) ($result['status'] ?? $successStatus)
        );
    }

    /**
     * Read the JSON body as an associative array, or an empty array.
     *
     * @return array<string, mixed>
     */
    protected function payload(): array
    {
        $raw = $this->request->getBody();

        if ($raw === '' || $raw === null) {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            // Fall back to form fields so both content types work.
            $post = $this->request->getPost();

            return is_array($post) ? $post : [];
        }

        return $decoded;
    }

    /**
     * Pagination parameters, with per_page capped at 100 (PRD Bab 9).
     *
     * @return array{page: int, per_page: int}
     */
    protected function pagination(): array
    {
        $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = (int) ($this->request->getGet('per_page') ?? 20);
        $perPage = min(100, max(1, $perPage));

        return ['page' => $page, 'per_page' => $perPage];
    }

    /**
     * Client IP for throttling.
     */
    protected function clientIp(): string
    {
        return (string) $this->request->getIPAddress();
    }

    /**
     * Cookie Secure flag (SEC-04).
     *
     * Production always sets it. On a local HTTP dev server CI4 refuses to
     * dispatch a Secure cookie at all, so the flag follows the scheme there.
     */
    protected function cookieSecure(): bool
    {
        return ENVIRONMENT === 'production' || $this->request->isSecure();
    }
}
