<?php

namespace ZiadAbdelati\PangolinSync\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use ZiadAbdelati\PangolinSync\Exceptions\PangolinApiException;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;
use ZiadAbdelati\PangolinSync\Support\NodeSiteResolver;
use ZiadAbdelati\PangolinSync\Support\PangolinEndpoint;

class PangolinSyncService
{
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
     * Reconcile a single subdomain row by ID.
     *
     * Reads the primary allocation, node, and egg tags via the query builder
     * (immune to Filament tenant scoping, just like GateSyncService).
     *
     * @return array{
     *     tcp_resource_id: int|null,
     *     tcp_target_id: int|null,
     *     udp_resource_id: int|null,
     *     udp_target_id: int|null,
     *     synced_proxy_port: int,
     *     synced_protocols: string,
     * }
     */
    public function syncById(int $subdomainId): array
    {
        $row = DB::table('pangolin_subdomains')
            ->join('servers', 'servers.id', '=', 'pangolin_subdomains.server_id')
            ->leftJoin('allocations', 'allocations.id', '=', 'servers.allocation_id')
            ->leftJoin('eggs', 'eggs.id', '=', 'servers.egg_id')
            ->where('pangolin_subdomains.id', $subdomainId)
            ->first([
                'pangolin_subdomains.id',
                'pangolin_subdomains.server_id',
                'pangolin_subdomains.name',
                'pangolin_subdomains.proxy_port',
                'pangolin_subdomains.tcp_resource_id',
                'pangolin_subdomains.tcp_target_id',
                'pangolin_subdomains.udp_resource_id',
                'pangolin_subdomains.udp_target_id',
                'pangolin_subdomains.synced_protocols',
                'servers.node_id',
                'allocations.ip as allocation_ip',
                'allocations.port as allocation_port',
                'eggs.tags as egg_tags',
            ]);

        if ($row === null) {
            throw new PangolinApiException("Pangolin subdomain #{$subdomainId} no longer exists.");
        }

        try {
            $result = $this->reconcileRow($row);

            DB::table('pangolin_subdomains')
                ->where('id', $subdomainId)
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

            Log::info('[pangolin-sync] synced server subdomain', [
                'subdomain_id' => $subdomainId,
                'server_id' => $row->server_id,
                'name' => $row->name,
                'proxy_port' => $result['synced_proxy_port'],
                'protocols' => $result['synced_protocols'],
                'tcp_resource_id' => $result['tcp_resource_id'],
                'udp_resource_id' => $result['udp_resource_id'],
            ]);

            return $result;
        } catch (Throwable $e) {
            DB::table('pangolin_subdomains')
                ->where('id', $subdomainId)
                ->update([
                    'last_error' => mb_substr($e->getMessage(), 0, 1000),
                    'updated_at' => now(),
                ]);

            throw $e;
        }
    }

    public function syncForServer(int $serverId): void
    {
        $id = DB::table('pangolin_subdomains')
            ->where('server_id', $serverId)
            ->value('id');

        if ($id !== null) {
            $this->syncById((int) $id);
        }
    }

    /**
     * Delete remote Pangolin resources for a removed subdomain or deleted server.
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
     * Reconcile every stored subdomain against Pangolin. Used on settings save.
     *
     * @return array{total: int, synced: int, failed: int, errors: list<string>}
     */
    public function syncAll(): array
    {
        $ids = DB::table('pangolin_subdomains')
            ->orderBy('id')
            ->pluck('id');

        $synced = 0;
        $failed = 0;
        $errors = [];

        foreach ($ids as $id) {
            try {
                $this->syncById((int) $id);
                $synced++;
            } catch (Throwable $e) {
                $failed++;
                $errors[] = $e->getMessage();
                Log::error('[pangolin-sync] syncAll item failed: ' . $e->getMessage(), ['subdomain_id' => $id]);
            }
        }

        return [
            'total' => $ids->count(),
            'synced' => $synced,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{
     *     tcp_resource_id: int|null,
     *     tcp_target_id: int|null,
     *     udp_resource_id: int|null,
     *     udp_target_id: int|null,
     *     synced_proxy_port: int,
     *     synced_protocols: string,
     * }
     */
    private function reconcileRow(object $row): array
    {
        $orgId = trim((string) config('pangolin-sync.org_id'));
        if ($orgId === '') {
            throw new PangolinApiException('Pangolin Organization ID is not configured.');
        }

        $allocationIp = $row->allocation_ip !== null ? trim((string) $row->allocation_ip) : null;
        $allocationPort = $row->allocation_port !== null ? (int) $row->allocation_port : null;

        if (!PangolinEndpoint::isValidAllocation($allocationIp, $allocationPort)) {
            throw new PangolinApiException(
                'Server does not have a routable primary allocation IP and port (wildcards like 0.0.0.0 or :: cannot be targeted by Pangolin).'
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

        $proxyPort = $row->proxy_port !== null ? (int) $row->proxy_port : $allocationPort;
        if ($proxyPort < 1 || $proxyPort > 65535) {
            throw new PangolinApiException("Invalid Pangolin proxy port: {$proxyPort}.");
        }

        $eggTags = $this->decodeEggTags($row->egg_tags);
        $defaultProtocol = (string) config('pangolin-sync.default_protocol', 'both');
        $protocols = EggTagResolver::resolveProtocols(
            eggTags: $eggTags,
            baseTag: (string) config('pangolin-sync.egg_tag', 'pangolin'),
            defaultProtocol: $defaultProtocol,
        );

        // If an egg's Pangolin tag was later removed while a subdomain already
        // exists, preserve its existing protocols (or fall back to default) so
        // we don't unexpectedly tear down a live resource on a tag edit.
        if ($protocols === null) {
            $stored = EggTagResolver::parseStoredProtocols(
                is_string($row->synced_protocols) ? $row->synced_protocols : null,
            );
            $protocols = $stored !== [] ? $stored : EggTagResolver::expandDefaultProtocol($defaultProtocol);
        }

        $fqdn = PangolinEndpoint::buildFqdn(
            (string) $row->name,
            (string) config('pangolin-sync.domain_suffix'),
        );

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
                'fqdn' => $fqdn,
                'target_ip' => $allocationIp,
                'target_port' => $allocationPort,
                'proxy_port' => $proxyPort,
                'protocols' => $protocols,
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
