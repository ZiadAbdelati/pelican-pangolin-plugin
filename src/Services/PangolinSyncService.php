<?php

namespace ZiadAbdelati\PangolinSync\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use ZiadAbdelati\PangolinSync\Exceptions\PangolinApiException;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;
use ZiadAbdelati\PangolinSync\Support\NodeSiteResolver;
use ZiadAbdelati\PangolinSync\Support\PangolinEndpoint;

class PangolinSyncService
{
    /** @var array<string, array{options: array<string, string>, error: string|null}> */
    private static array $siteOptionsCache = [];

    /** @var array<string, array{options: array<string, string>, error: string|null}> */
    private static array $labelOptionsCache = [];

    public function __construct(private readonly HttpTransportInterface $transport) {}

    public function makeClient(): PangolinApiClient
    {
        return new PangolinApiClient(
            apiUrl: (string) config('pangolin-sync.api_url'),
            apiKey: (string) config('pangolin-sync.api_key'),
            transport: $this->transport,
        );
    }

    /**
     * Fetch Pangolin sites formatted as dropdown options (`siteId => label`).
     * Falls back to configured credentials for any blank parameter and caches
     * results for the duration of the current request.
     *
     * @return array{options: array<string, string>, error: string|null}
     */
    public function fetchSiteOptions(
        ?string $apiUrl = null,
        ?string $apiKey = null,
        ?string $orgId = null,
    ): array {
        $resolvedUrl = rtrim(trim($apiUrl !== null && trim($apiUrl) !== '' ? $apiUrl : (string) config('pangolin-sync.api_url')), '/');
        $resolvedKey = trim($apiKey !== null && trim($apiKey) !== '' ? $apiKey : (string) config('pangolin-sync.api_key'));
        $resolvedOrg = trim($orgId !== null && trim($orgId) !== '' ? $orgId : (string) config('pangolin-sync.org_id'));

        if ($resolvedUrl === '' || $resolvedKey === '' || $resolvedOrg === '') {
            return ['options' => [], 'error' => null];
        }

        $cacheKey = hash('sha256', $resolvedUrl . "\0" . $resolvedKey . "\0" . $resolvedOrg);
        if (isset(self::$siteOptionsCache[$cacheKey])) {
            return self::$siteOptionsCache[$cacheKey];
        }

        try {
            $client = new PangolinApiClient($resolvedUrl, $resolvedKey, $this->transport);
            $sites = $client->listSites($resolvedOrg);
            $result = [
                'options' => PangolinEndpoint::formatSiteOptions($sites),
                'error' => null,
            ];
        } catch (PangolinApiException $e) {
            $message = $e->getMessage();
            if ($e->isNotFound()) {
                $message .= ' Make sure you are using your Integration API URL (port 3003, e.g. https://api.example.com) rather than the Pangolin dashboard URL, and that flags.enable_integration_api is true.';
            }

            $result = [
                'options' => [],
                'error' => $message,
            ];
        } catch (Throwable $e) {
            $result = [
                'options' => [],
                'error' => $e->getMessage(),
            ];
        }

        return self::$siteOptionsCache[$cacheKey] = $result;
    }

    /**
     * Fetch Pangolin organization labels formatted as dropdown options
     * (`labelId => name (#id)`). Falls back to configured credentials for any
     * blank parameter and caches results for the current request.
     *
     * @return array{options: array<string, string>, error: string|null}
     */
    public function fetchLabelOptions(
        ?string $apiUrl = null,
        ?string $apiKey = null,
        ?string $orgId = null,
    ): array {
        $resolvedUrl = rtrim(trim($apiUrl !== null && trim($apiUrl) !== '' ? $apiUrl : (string) config('pangolin-sync.api_url')), '/');
        $resolvedKey = trim($apiKey !== null && trim($apiKey) !== '' ? $apiKey : (string) config('pangolin-sync.api_key'));
        $resolvedOrg = trim($orgId !== null && trim($orgId) !== '' ? $orgId : (string) config('pangolin-sync.org_id'));

        if ($resolvedUrl === '' || $resolvedKey === '' || $resolvedOrg === '') {
            return ['options' => [], 'error' => null];
        }

        $cacheKey = hash('sha256', $resolvedUrl . "\0" . $resolvedKey . "\0" . $resolvedOrg);
        if (isset(self::$labelOptionsCache[$cacheKey])) {
            return self::$labelOptionsCache[$cacheKey];
        }

        try {
            $client = new PangolinApiClient($resolvedUrl, $resolvedKey, $this->transport);
            $labels = $client->listLabels($resolvedOrg);
            $result = [
                'options' => PangolinEndpoint::formatLabelOptions($labels),
                'error' => null,
            ];
        } catch (PangolinApiException $e) {
            $message = $e->getMessage();
            if ($e->isForbidden()) {
                $message .= ' Grant Label -> List Labels (and Attach/Detach Label) permissions to your API key to use resource labels.';
            } elseif ($e->isNotFound()) {
                $message .= ' Make sure you are using your Integration API URL (port 3003, e.g. https://api.example.com) and that flags.enable_integration_api is true.';
            }

            $result = [
                'options' => [],
                'error' => $message,
            ];
        } catch (Throwable $e) {
            $result = [
                'options' => [],
                'error' => $e->getMessage(),
            ];
        }

        return self::$labelOptionsCache[$cacheKey] = $result;
    }

    public function isConfigured(): bool
    {
        $apiUrl = trim((string) config('pangolin-sync.api_url'));
        $apiKey = trim((string) config('pangolin-sync.api_key'));
        $orgId = trim((string) config('pangolin-sync.org_id'));
        $siteId = config('pangolin-sync.site_id');
        $nodeMap = NodeSiteResolver::parseMap(config('pangolin-sync.node_site_map'));

        return $apiUrl !== ''
            && $apiKey !== ''
            && $orgId !== ''
            && (($siteId !== null && (int) $siteId > 0) || $nodeMap !== []);
    }

    /**
     * Verify API credentials and organization access, and check that the
     * configured default site exists (when a default site ID is set).
     *
     * @return array{sites: int}
     */
    public function verifyConnection(): array
    {
        $orgId = trim((string) config('pangolin-sync.org_id'));
        if ($orgId === '') {
            throw new PangolinApiException('Pangolin Organization ID is not configured.');
        }

        $sites = $this->makeClient()->listSites($orgId);

        $defaultSiteId = config('pangolin-sync.site_id');
        if ($defaultSiteId !== null && $sites !== []) {
            $siteIds = array_map(
                static fn (array $site): int => (int) ($site['siteId'] ?? 0),
                $sites,
            );

            if (!in_array((int) $defaultSiteId, $siteIds, true)) {
                throw new PangolinApiException(sprintf(
                    'Default Pangolin Site ID %d was not found in organization "%s".',
                    (int) $defaultSiteId,
                    $orgId,
                ));
            }
        }

        return ['sites' => count($sites)];
    }

    /**
     * Reconcile a single route row by ID.
     *
     * When `enabled` is true, creates/updates the Pangolin raw TCP/UDP resources
     * and targets. When `enabled` is false, deletes any remote Pangolin resources
     * so the port is freed while keeping the route row disabled.
     *
     * @param  list<int>  $detachLabelIds
     * @return array{
     *     tcp_resource_id: int|null,
     *     tcp_target_id: int|null,
     *     udp_resource_id: int|null,
     *     udp_target_id: int|null,
     *     synced_proxy_port: int|null,
     *     synced_protocols: string|null,
     * }
     */
    public function syncById(int $routeId, array $detachLabelIds = []): array
    {
        $row = DB::table('pangolin_routes')
            ->join('servers', 'servers.id', '=', 'pangolin_routes.server_id')
            ->leftJoin('allocations', 'allocations.id', '=', 'pangolin_routes.allocation_id')
            ->leftJoin('eggs', 'eggs.id', '=', 'servers.egg_id')
            ->where('pangolin_routes.id', $routeId)
            ->first([
                'pangolin_routes.id',
                'pangolin_routes.server_id',
                'pangolin_routes.allocation_id',
                'pangolin_routes.enabled',
                'pangolin_routes.tcp_resource_id',
                'pangolin_routes.tcp_target_id',
                'pangolin_routes.udp_resource_id',
                'pangolin_routes.udp_target_id',
                'pangolin_routes.synced_protocols',
                'servers.name as server_name',
                'servers.node_id',
                'allocations.server_id as allocation_server_id',
                'allocations.ip as allocation_ip',
                'allocations.port as allocation_port',
                'eggs.tags as egg_tags',
            ]);

        if ($row === null) {
            throw new PangolinApiException("Pangolin route #{$routeId} no longer exists.");
        }

        $tcpId = $row->tcp_resource_id !== null ? (int) $row->tcp_resource_id : null;
        $udpId = $row->udp_resource_id !== null ? (int) $row->udp_resource_id : null;

        try {
            if (!(bool) $row->enabled) {
                $this->deleteRemoteResources($tcpId, $udpId);

                $cleared = [
                    'tcp_resource_id' => null,
                    'tcp_target_id' => null,
                    'udp_resource_id' => null,
                    'udp_target_id' => null,
                    'synced_proxy_port' => null,
                    'synced_protocols' => null,
                ];

                DB::table('pangolin_routes')
                    ->where('id', $routeId)
                    ->update($cleared + [
                        'last_error' => null,
                        'updated_at' => now(),
                    ]);

                return $cleared;
            }

            $result = $this->reconcileRow($row, $detachLabelIds);

            DB::table('pangolin_routes')
                ->where('id', $routeId)
                ->update([
                    'tcp_resource_id' => $result['tcp_resource_id'],
                    'tcp_target_id' => $result['tcp_target_id'],
                    'udp_resource_id' => $result['udp_resource_id'],
                    'udp_target_id' => $result['udp_target_id'],
                    'synced_proxy_port' => $result['synced_proxy_port'],
                    'synced_protocols' => $result['synced_protocols'],
                    'last_error' => null,
                    'updated_at' => now(),
                ]);

            Log::info('[pangolin-sync] synced allocation route', [
                'route_id' => $routeId,
                'server_id' => $row->server_id,
                'allocation_id' => $row->allocation_id,
                'proxy_port' => $result['synced_proxy_port'],
                'protocols' => $result['synced_protocols'],
                'tcp_resource_id' => $result['tcp_resource_id'],
                'udp_resource_id' => $result['udp_resource_id'],
            ]);

            return $result;
        } catch (Throwable $e) {
            DB::table('pangolin_routes')
                ->where('id', $routeId)
                ->update([
                    'last_error' => mb_substr($e->getMessage(), 0, 1000),
                    'updated_at' => now(),
                ]);

            throw $e;
        }
    }

    /**
     * Automatically create and sync the primary allocation route for a server
     * if its egg matches the configured Pangolin tag and no route row exists
     * for its primary allocation yet.
     *
     * Respects an existing disabled row (`enabled = false`) so manual user
     * toggles are never overwritten.
     */
    public function ensurePrimaryRouteForServer(int $serverId, bool $syncNow = true): ?int
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $server = DB::table('servers')
            ->leftJoin('allocations', 'allocations.id', '=', 'servers.allocation_id')
            ->leftJoin('eggs', 'eggs.id', '=', 'servers.egg_id')
            ->where('servers.id', $serverId)
            ->first([
                'servers.id',
                'servers.allocation_id',
                'allocations.ip as allocation_ip',
                'allocations.port as allocation_port',
                'eggs.tags as egg_tags',
            ]);

        if ($server === null || $server->allocation_id === null) {
            return null;
        }

        $eggTags = $this->decodeEggTags($server->egg_tags);
        if (!EggTagResolver::matches($eggTags, (string) config('pangolin-sync.egg_tag', 'pangolin'))) {
            return null;
        }

        $allocationIp = $server->allocation_ip !== null ? trim((string) $server->allocation_ip) : null;
        $allocationPort = $server->allocation_port !== null ? (int) $server->allocation_port : null;

        if (!PangolinEndpoint::isValidAllocation($allocationIp, $allocationPort)) {
            return null;
        }

        $allocationId = (int) $server->allocation_id;
        $existing = DB::table('pangolin_routes')
            ->where('allocation_id', $allocationId)
            ->first(['id', 'server_id', 'enabled', 'tcp_resource_id', 'udp_resource_id']);

        if ($existing !== null) {
            if ((int) $existing->server_id !== $serverId) {
                DB::table('pangolin_routes')
                    ->where('id', $existing->id)
                    ->update([
                        'server_id' => $serverId,
                        'updated_at' => now(),
                    ]);
            }

            if (
                $syncNow
                && (bool) $existing->enabled
                && $existing->tcp_resource_id === null
                && $existing->udp_resource_id === null
            ) {
                $this->syncById((int) $existing->id);
            }

            return (int) $existing->id;
        }

        $now = now();

        try {
            $routeId = (int) DB::table('pangolin_routes')->insertGetId([
                'server_id' => $serverId,
                'allocation_id' => $allocationId,
                'enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException) {
            // Concurrent request already inserted the row for this allocation.
            $existingId = DB::table('pangolin_routes')
                ->where('allocation_id', $allocationId)
                ->value('id');

            return $existingId !== null ? (int) $existingId : null;
        }

        if ($syncNow) {
            $this->syncById($routeId);
        }

        return $routeId;
    }

    /**
     * Ensure the primary allocation route exists (if the egg is tagged) and
     * reconcile all enabled routes belonging to the server.
     */
    public function syncForServer(int $serverId): void
    {
        $ensuredId = $this->ensurePrimaryRouteForServer($serverId, syncNow: false);

        $rows = DB::table('pangolin_routes')
            ->where('server_id', $serverId)
            ->orderBy('id')
            ->get(['id', 'enabled', 'tcp_resource_id', 'udp_resource_id']);

        foreach ($rows as $row) {
            $routeId = (int) $row->id;
            $needsSync = (bool) $row->enabled
                || $row->tcp_resource_id !== null
                || $row->udp_resource_id !== null
                || $routeId === $ensuredId;

            if (!$needsSync) {
                continue;
            }

            $this->syncById($routeId);
        }
    }

    /**
     * Sync an allocation when its IP or port changes.
     */
    public function syncForAllocation(int $allocationId, ?int $serverId): void
    {
        $row = DB::table('pangolin_routes')
            ->where('allocation_id', $allocationId)
            ->first(['id', 'enabled', 'tcp_resource_id', 'udp_resource_id']);

        if ($row !== null) {
            if ((bool) $row->enabled || $row->tcp_resource_id !== null || $row->udp_resource_id !== null) {
                $this->syncById((int) $row->id);
            }

            return;
        }

        if ($serverId !== null) {
            $isPrimary = DB::table('servers')
                ->where('id', $serverId)
                ->where('allocation_id', $allocationId)
                ->exists();

            if ($isPrimary) {
                $this->ensurePrimaryRouteForServer($serverId);
            }
        }
    }

    /**
     * Clean up a route and its remote Pangolin resources when an allocation is
     * unassigned from its server or moved to a different server.
     */
    public function handleAllocationReassigned(int $allocationId, ?int $newServerId): void
    {
        $row = DB::table('pangolin_routes')
            ->where('allocation_id', $allocationId)
            ->first(['id', 'server_id', 'tcp_resource_id', 'udp_resource_id']);

        if ($row === null) {
            return;
        }

        if ($newServerId !== null && (int) $row->server_id === $newServerId) {
            return;
        }

        $tcpId = $row->tcp_resource_id !== null ? (int) $row->tcp_resource_id : null;
        $udpId = $row->udp_resource_id !== null ? (int) $row->udp_resource_id : null;

        DB::table('pangolin_routes')->where('id', $row->id)->delete();

        $this->deleteRemoteResources($tcpId, $udpId);
    }

    /**
     * Re-sync existing routes and auto-provision primary routes for all servers
     * using an egg whose tags were updated.
     */
    public function syncForEgg(int $eggId): void
    {
        $serverIds = DB::table('servers')
            ->where('egg_id', $eggId)
            ->pluck('id');

        foreach ($serverIds as $serverId) {
            try {
                $this->syncForServer((int) $serverId);
            } catch (Throwable $e) {
                Log::error('[pangolin-sync] egg-tag resync failed: ' . $e->getMessage(), [
                    'egg_id' => $eggId,
                    'server_id' => (int) $serverId,
                ]);
                report($e);
            }
        }
    }

    /**
     * Delete remote Pangolin resources for a removed/disabled route or deleted server.
     */
    public function deleteRemoteResources(?int $tcpResourceId, ?int $udpResourceId): void
    {
        if ($tcpResourceId === null && $udpResourceId === null) {
            return;
        }

        $reconciler = new PangolinResourceReconciler($this->makeClient());
        $reconciler->deleteResources($tcpResourceId, $udpResourceId);

        Log::info('[pangolin-sync] deleted remote Pangolin resource(s)', [
            'tcp_resource_id' => $tcpResourceId,
            'udp_resource_id' => $udpResourceId,
        ]);
    }

    /**
     * Ensure primary routes exist for all tagged servers and reconcile every
     * active route against Pangolin. Used on settings save.
     *
     * @param  list<int>  $detachLabelIds
     * @return array{total: int, synced: int, failed: int, errors: list<string>}
     */
    public function syncAll(array $detachLabelIds = []): array
    {
        $this->provisionMissingPrimaryRoutes();

        $rows = DB::table('pangolin_routes')
            ->where(function ($query): void {
                $query->where('enabled', true)
                    ->orWhereNotNull('tcp_resource_id')
                    ->orWhereNotNull('udp_resource_id');
            })
            ->orderBy('id')
            ->pluck('id');

        $synced = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $id) {
            try {
                $this->syncById((int) $id, $detachLabelIds);
                $synced++;
            } catch (Throwable $e) {
                $failed++;
                $errors[] = $e->getMessage();
                Log::error('[pangolin-sync] syncAll item failed: ' . $e->getMessage(), ['route_id' => $id]);
            }
        }

        return [
            'total' => $rows->count(),
            'synced' => $synced,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    private function provisionMissingPrimaryRoutes(): void
    {
        if (!$this->isConfigured()) {
            return;
        }

        $servers = DB::table('servers')
            ->leftJoin('allocations', 'allocations.id', '=', 'servers.allocation_id')
            ->leftJoin('eggs', 'eggs.id', '=', 'servers.egg_id')
            ->leftJoin('pangolin_routes', 'pangolin_routes.allocation_id', '=', 'servers.allocation_id')
            ->whereNull('pangolin_routes.id')
            ->whereNotNull('servers.allocation_id')
            ->get([
                'servers.id',
                'servers.allocation_id',
                'allocations.ip as allocation_ip',
                'allocations.port as allocation_port',
                'eggs.tags as egg_tags',
            ]);

        $baseTag = (string) config('pangolin-sync.egg_tag', 'pangolin');
        $now = now();

        foreach ($servers as $server) {
            $eggTags = $this->decodeEggTags($server->egg_tags);
            if (!EggTagResolver::matches($eggTags, $baseTag)) {
                continue;
            }

            $ip = $server->allocation_ip !== null ? trim((string) $server->allocation_ip) : null;
            $port = $server->allocation_port !== null ? (int) $server->allocation_port : null;

            if (!PangolinEndpoint::isValidAllocation($ip, $port)) {
                continue;
            }

            try {
                DB::table('pangolin_routes')->insert([
                    'server_id' => (int) $server->id,
                    'allocation_id' => (int) $server->allocation_id,
                    'enabled' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (QueryException) {
                // Ignore race condition if inserted concurrently.
            }
        }
    }

    /**
     * @param  list<int>  $detachLabelIds
     * @return array{
     *     tcp_resource_id: int|null,
     *     tcp_target_id: int|null,
     *     udp_resource_id: int|null,
     *     udp_target_id: int|null,
     *     synced_proxy_port: int,
     *     synced_protocols: string,
     * }
     */
    private function reconcileRow(object $row, array $detachLabelIds = []): array
    {
        $orgId = trim((string) config('pangolin-sync.org_id'));
        if ($orgId === '') {
            throw new PangolinApiException('Pangolin Organization ID is not configured.');
        }

        if ($row->allocation_server_id === null || (int) $row->allocation_server_id !== (int) $row->server_id) {
            throw new PangolinApiException('This allocation is no longer assigned to the server.');
        }

        $allocationIp = $row->allocation_ip !== null ? trim((string) $row->allocation_ip) : null;
        $allocationPort = $row->allocation_port !== null ? (int) $row->allocation_port : null;

        if (!PangolinEndpoint::isValidAllocation($allocationIp, $allocationPort)) {
            throw new PangolinApiException(
                'Allocation does not have a routable IP and port (wildcards like 0.0.0.0 or :: cannot be targeted by Pangolin).'
            );
        }

        $nodeId = $row->node_id !== null ? (int) $row->node_id : null;
        $defaultSiteId = config('pangolin-sync.site_id');
        $siteId = NodeSiteResolver::resolve(
            nodeId: $nodeId,
            defaultSiteId: $defaultSiteId !== null ? (int) $defaultSiteId : null,
            nodeSiteMap: config('pangolin-sync.node_site_map'),
        );

        if ($siteId === null) {
            throw new PangolinApiException(
                'No Pangolin Site ID is configured (set a default Site ID or a per-node override in plugin settings).'
            );
        }

        $eggTags = $this->decodeEggTags($row->egg_tags);
        $defaultProtocol = (string) config('pangolin-sync.default_protocol', 'both');
        $protocols = EggTagResolver::resolveProtocols(
            eggTags: $eggTags,
            baseTag: (string) config('pangolin-sync.egg_tag', 'pangolin'),
            defaultProtocol: $defaultProtocol,
        );

        // If an egg's Pangolin tag was later removed while a route already
        // exists, preserve its existing protocols (or fall back to default) so
        // we don't unexpectedly tear down a live resource on a tag edit.
        if ($protocols === null) {
            $stored = EggTagResolver::parseStoredProtocols(
                is_string($row->synced_protocols) ? $row->synced_protocols : null,
            );
            $protocols = $stored !== [] ? $stored : EggTagResolver::expandDefaultProtocol($defaultProtocol);
        }

        $label = trim((string) ($row->server_name ?? ''));
        if ($label === '') {
            $label = PangolinEndpoint::normalizeDomain((string) config('pangolin-sync.domain'));
        }
        if ($label === '') {
            $label = 'Server #' . $row->server_id;
        }

        $reconciler = new PangolinResourceReconciler($this->makeClient());

        return $reconciler->reconcile(
            current: [
                'tcp_resource_id' => $row->tcp_resource_id !== null ? (int) $row->tcp_resource_id : null,
                'tcp_target_id' => $row->tcp_target_id !== null ? (int) $row->tcp_target_id : null,
                'udp_resource_id' => $row->udp_resource_id !== null ? (int) $row->udp_resource_id : null,
                'udp_target_id' => $row->udp_target_id !== null ? (int) $row->udp_target_id : null,
            ],
            desired: [
                'org_id' => $orgId,
                'site_id' => $siteId,
                'label' => $label,
                'target_ip' => $allocationIp,
                'target_port' => $allocationPort,
                'proxy_port' => $allocationPort,
                'protocols' => $protocols,
                'label_ids' => PangolinEndpoint::parseLabelIds(config('pangolin-sync.label_ids')),
                'detach_label_ids' => $detachLabelIds,
            ],
        );
    }

    /**
     * @return array<int, mixed>|null
     */
    private function decodeEggTags(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
