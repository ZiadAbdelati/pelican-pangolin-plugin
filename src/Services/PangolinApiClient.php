<?php

namespace ZiadAbdelati\PangolinSync\Services;

use InvalidArgumentException;
use Throwable;
use ZiadAbdelati\PangolinSync\Exceptions\PangolinApiException;

class PangolinApiClient
{
    private readonly string $baseUrl;

    public function __construct(
        string $apiUrl,
        private readonly string $apiKey,
        private readonly HttpTransportInterface $transport,
    ) {
        $this->baseUrl = self::normalizeBaseUrl($apiUrl);
    }

    public static function normalizeBaseUrl(string $apiUrl): string
    {
        $trimmed = rtrim(trim($apiUrl), '/');

        if ($trimmed === '') {
            return '';
        }

        if (str_ends_with($trimmed, '/v1')) {
            return $trimmed;
        }

        return $trimmed . '/v1';
    }

    /**
     * List sites in an organization (also useful to verify API URL, API key, and orgId).
     *
     * @return list<array<string, mixed>>
     */
    public function listSites(string $orgId): array
    {
        $data = $this->request('GET', '/org/' . rawurlencode($orgId) . '/sites');

        return is_array($data['sites'] ?? null) ? array_values($data['sites']) : [];
    }

    /**
     * List labels in an organization (paginated up to 1,000 labels).
     *
     * @return list<array<string, mixed>>
     */
    public function listLabels(string $orgId): array
    {
        $all = [];
        $page = 1;
        $pageSize = 100;
        $maxPages = 10;

        while ($page <= $maxPages) {
            $path = sprintf(
                '/org/%s/labels?pageSize=%d&page=%d',
                rawurlencode($orgId),
                $pageSize,
                $page,
            );
            $data = $this->request('GET', $path);
            $batch = is_array($data['labels'] ?? null) ? array_values($data['labels']) : [];

            foreach ($batch as $item) {
                if (is_array($item)) {
                    $all[] = $item;
                }
            }

            $total = isset($data['pagination']['total']) ? (int) $data['pagination']['total'] : count($all);
            if ($batch === [] || count($all) >= $total || count($batch) < $pageSize) {
                break;
            }

            $page++;
        }

        return $all;
    }

    /**
     * Attach a label to a public resource. Treats 409 Conflict as already attached.
     */
    public function attachLabelToResource(string $orgId, int $labelId, int $resourceId): void
    {
        try {
            $this->request(
                'PUT',
                '/org/' . rawurlencode($orgId) . '/label/' . $labelId . '/attach',
                ['resourceId' => $resourceId],
            );
        } catch (PangolinApiException $e) {
            if (!$e->isConflict()) {
                throw $e;
            }
        }
    }

    /**
     * Detach a label from a public resource. Treats 404 Not Found as already detached.
     */
    public function detachLabelFromResource(string $orgId, int $labelId, int $resourceId): void
    {
        try {
            $this->request(
                'PUT',
                '/org/' . rawurlencode($orgId) . '/label/' . $labelId . '/detach',
                ['resourceId' => $resourceId],
            );
        } catch (PangolinApiException $e) {
            if (!$e->isNotFound()) {
                throw $e;
            }
        }
    }

    /**
     * Create a raw TCP or UDP public resource in Pangolin.
     *
     * @return array<string, mixed>
     */
    public function createRawResource(string $orgId, string $name, string $mode, int $proxyPort): array
    {
        $mode = strtolower(trim($mode));
        if ($mode !== 'tcp' && $mode !== 'udp') {
            throw new InvalidArgumentException("Raw resource mode must be 'tcp' or 'udp', got '{$mode}'.");
        }

        return $this->request('PUT', '/org/' . rawurlencode($orgId) . '/public-resource', [
            'name' => $name,
            'mode' => $mode,
            'proxyPort' => $proxyPort,
        ]);
    }

    /**
     * Update an existing raw TCP or UDP public resource.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateRawResource(int $resourceId, array $payload): array
    {
        return $this->request('POST', '/public-resource/' . $resourceId, $payload);
    }

    /**
     * Delete a public resource (and its targets). Treats 404 as already deleted.
     */
    public function deleteResource(int $resourceId): void
    {
        try {
            $this->request('DELETE', '/public-resource/' . $resourceId);
        } catch (PangolinApiException $e) {
            if (!$e->isNotFound()) {
                throw $e;
            }
        }
    }

    /**
     * Attach a backend target to a public resource.
     *
     * @return array<string, mixed>
     */
    public function createTarget(
        int $resourceId,
        int $siteId,
        string $ip,
        int $port,
        string $mode,
        bool $enabled = true,
    ): array {
        $mode = strtolower(trim($mode));
        if ($mode !== 'tcp' && $mode !== 'udp') {
            throw new InvalidArgumentException("Target mode must be 'tcp' or 'udp', got '{$mode}'.");
        }

        return $this->request('PUT', '/public-resource/' . $resourceId . '/target', [
            'siteId' => $siteId,
            'ip' => $ip,
            'port' => $port,
            'mode' => $mode,
            'enabled' => $enabled,
        ]);
    }

    /**
     * Update an existing resource target.
     *
     * @return array<string, mixed>
     */
    public function updateTarget(
        int $targetId,
        int $siteId,
        string $ip,
        int $port,
        string $mode,
        bool $enabled = true,
    ): array {
        $mode = strtolower(trim($mode));
        if ($mode !== 'tcp' && $mode !== 'udp') {
            throw new InvalidArgumentException("Target mode must be 'tcp' or 'udp', got '{$mode}'.");
        }

        return $this->request('POST', '/target/' . $targetId, [
            'siteId' => $siteId,
            'ip' => $ip,
            'port' => $port,
            'mode' => $mode,
            'enabled' => $enabled,
        ]);
    }

    /**
     * Delete a target. Treats 404 as already deleted.
     */
    public function deleteTarget(int $targetId): void
    {
        try {
            $this->request('DELETE', '/target/' . $targetId);
        } catch (PangolinApiException $e) {
            if (!$e->isNotFound()) {
                throw $e;
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        if ($this->baseUrl === '') {
            throw new PangolinApiException('Pangolin API URL is not configured.');
        }

        if (trim($this->apiKey) === '') {
            throw new PangolinApiException('Pangolin API key is not configured.');
        }

        $url = $this->baseUrl . $path;
        $headers = [
            'Authorization' => 'Bearer ' . trim($this->apiKey),
            'Accept' => 'application/json',
        ];

        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        try {
            $response = $this->transport->send($method, $url, $headers, $payload);
        } catch (Throwable $e) {
            throw new PangolinApiException(
                sprintf('Pangolin API request failed (%s %s): %s', $method, $path, $e->getMessage()),
                0,
                null,
                $e,
            );
        }

        $status = $response['status'];
        $decoded = null;

        if ($response['body'] !== '') {
            $json = json_decode($response['body'], true);
            if (is_array($json)) {
                $decoded = $json;
            }
        }

        $envelopeError = is_array($decoded) && (
            ($decoded['error'] ?? false) === true
            || (array_key_exists('success', $decoded) && $decoded['success'] === false)
        );

        if ($status < 200 || $status >= 300 || $envelopeError) {
            $message = is_array($decoded) && is_string($decoded['message'] ?? null) && $decoded['message'] !== ''
                ? $decoded['message']
                : sprintf('Pangolin API returned HTTP %d for %s %s', $status, $method, $path);

            throw new PangolinApiException($message, $status, $decoded);
        }

        if (is_array($decoded) && array_key_exists('data', $decoded)) {
            return is_array($decoded['data']) ? $decoded['data'] : [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
