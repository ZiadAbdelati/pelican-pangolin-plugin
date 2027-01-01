<?php

namespace ZiadAbdelati\PangolinSync\Providers;

use App\Filament\Admin\Resources\Servers\ServerResource;
use App\Models\Allocation;
use App\Models\Egg;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Throwable;
use WeakMap;
use ZiadAbdelati\PangolinSync\Filament\Admin\Resources\Servers\RelationManagers\PangolinSubdomainRelationManager;
use ZiadAbdelati\PangolinSync\Models\PangolinSubdomain;
use ZiadAbdelati\PangolinSync\Services\HttpTransportInterface;
use ZiadAbdelati\PangolinSync\Services\LaravelHttpTransport;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;

class PangolinSyncPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(HttpTransportInterface::class, LaravelHttpTransport::class);

        ServerResource::registerCustomRelations(PangolinSubdomainRelationManager::class);
    }

    public function boot(): void
    {
        // hasMany + unique(server_id) => effectively one Pangolin subdomain per server.
        Server::resolveRelationUsing(
            'pangolinSubdomains',
            fn (Server $server) => $server->hasMany(PangolinSubdomain::class, 'server_id', 'id'),
        );

        // Re-sync when a server's primary allocation IP or port changes.
        Allocation::saved(function (Allocation $allocation): void {
            if ($allocation->server_id === null || !$allocation->wasChanged(['ip', 'port'])) {
                return;
            }

            if (
                $this->hasSubdomain($allocation->server_id)
                && DB::table('servers')
                    ->where('id', $allocation->server_id)
                    ->where('allocation_id', $allocation->id)
                    ->exists()
            ) {
                $serverId = (int) $allocation->server_id;
                DB::afterCommit(fn () => $this->syncServer($serverId));
            }
        });

        // Re-sync when a server's primary allocation, node (Site ID), or egg (protocol tags) changes.
        Server::saved(function (Server $server): void {
            if ($server->wasChanged(['allocation_id', 'node_id', 'egg_id']) && $this->hasSubdomain($server->id)) {
                $serverId = (int) $server->id;
                DB::afterCommit(fn () => $this->syncServer($serverId));
            }
        });

        // Re-sync affected servers if an egg's tags change (e.g. pangolin -> pangolin-udp).
        Egg::saved(function (Egg $egg): void {
            if (!$egg->wasChanged('tags') || !$this->tableExists()) {
                return;
            }

            $subdomainIds = DB::table('pangolin_subdomains')
                ->join('servers', 'servers.id', '=', 'pangolin_subdomains.server_id')
                ->where('servers.egg_id', $egg->id)
                ->pluck('pangolin_subdomains.id');

            if ($subdomainIds->isEmpty()) {
                return;
            }

            $ids = $subdomainIds->map(static fn ($id): int => (int) $id)->all();

            DB::afterCommit(function () use ($ids): void {
                foreach ($ids as $id) {
                    try {
                        app(PangolinSyncService::class)->syncById($id);
                    } catch (Throwable $e) {
                        Log::error('[pangolin-sync] egg-tag resync failed: ' . $e->getMessage(), [
                            'subdomain_id' => $id,
                        ]);
                        report($e);
                    }
                }
            });
        });

        // Clean up Pangolin resources when a server is deleted. Because
        // pangolin_subdomains.server_id uses ON DELETE CASCADE, the database
        // removes the row without firing PangolinSubdomain::deleted. Capture
        // the remote resource IDs in `deleting` and delete them after commit.
        /** @var WeakMap<Server, array{tcp: int|null, udp: int|null}> $deletingResources */
        $deletingResources = new WeakMap();

        Server::deleting(function (Server $server) use ($deletingResources): void {
            if (!$this->tableExists()) {
                return;
            }

            $row = DB::table('pangolin_subdomains')
                ->where('server_id', $server->id)
                ->first(['tcp_resource_id', 'udp_resource_id']);

            if ($row !== null && ($row->tcp_resource_id !== null || $row->udp_resource_id !== null)) {
                $deletingResources[$server] = [
                    'tcp' => $row->tcp_resource_id !== null ? (int) $row->tcp_resource_id : null,
                    'udp' => $row->udp_resource_id !== null ? (int) $row->udp_resource_id : null,
                ];
            }
        });

        Server::deleted(function (Server $server) use ($deletingResources): void {
            if (!isset($deletingResources[$server])) {
                return;
            }

            $ids = $deletingResources[$server];
            unset($deletingResources[$server]);

            DB::afterCommit(static function () use ($ids): void {
                try {
                    app(PangolinSyncService::class)->deleteRemoteResources($ids['tcp'], $ids['udp']);
                } catch (Throwable $e) {
                    Log::error('[pangolin-sync] server-delete cleanup failed: ' . $e->getMessage(), $ids);
                    report($e);
                }
            });
        });
    }

    private function hasSubdomain(int $serverId): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        return PangolinSubdomain::where('server_id', $serverId)->exists();
    }

    private function tableExists(): bool
    {
        static $tableExists = false;

        return $tableExists ?: ($tableExists = Schema::hasTable('pangolin_subdomains'));
    }

    private function syncServer(int $serverId): void
    {
        try {
            app(PangolinSyncService::class)->syncForServer($serverId);
        } catch (Throwable $e) {
            Log::error('[pangolin-sync] sync failed: ' . $e->getMessage(), ['server_id' => $serverId]);
            report($e);
        }
    }
}
