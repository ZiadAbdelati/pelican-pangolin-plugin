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
use ZiadAbdelati\PangolinSync\Filament\Admin\Resources\Servers\RelationManagers\PangolinRouteRelationManager;
use ZiadAbdelati\PangolinSync\Models\PangolinRoute;
use ZiadAbdelati\PangolinSync\Services\HttpTransportInterface;
use ZiadAbdelati\PangolinSync\Services\LaravelHttpTransport;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;

class PangolinSyncPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(HttpTransportInterface::class, LaravelHttpTransport::class);

        ServerResource::registerCustomRelations(PangolinRouteRelationManager::class);
    }

    public function boot(): void
    {
        Server::resolveRelationUsing(
            'pangolinRoutes',
            fn (Server $server) => $server->hasMany(PangolinRoute::class, 'server_id', 'id'),
        );

        // Automatically create and sync the primary allocation route when a
        // new server is created with a Pangolin-tagged egg.
        Server::created(function (Server $server): void {
            if (!$this->tableExists()) {
                return;
            }

            $serverId = (int) $server->id;
            DB::afterCommit(fn () => $this->ensurePrimaryRoute($serverId));
        });

        // Re-sync when a server's primary allocation, node (Site ID), egg
        // (protocol tags), or name changes.
        Server::saved(function (Server $server): void {
            if ($server->wasRecentlyCreated || !$this->tableExists()) {
                return;
            }

            if ($server->wasChanged(['allocation_id', 'node_id', 'egg_id', 'name'])) {
                $serverId = (int) $server->id;
                DB::afterCommit(fn () => $this->syncServer($serverId));
            }
        });

        // Keep routes in sync when allocations are updated, unassigned, or reassigned.
        Allocation::saved(function (Allocation $allocation): void {
            if (!$this->tableExists()) {
                return;
            }

            $allocationId = (int) $allocation->id;
            $serverId = $allocation->server_id !== null ? (int) $allocation->server_id : null;

            if ($allocation->wasChanged('server_id')) {
                DB::afterCommit(static function () use ($allocationId, $serverId): void {
                    try {
                        app(PangolinSyncService::class)->handleAllocationReassigned($allocationId, $serverId);
                    } catch (Throwable $e) {
                        Log::error('[pangolin-sync] allocation reassignment cleanup failed: ' . $e->getMessage(), [
                            'allocation_id' => $allocationId,
                            'server_id' => $serverId,
                        ]);
                        report($e);
                    }
                });

                return;
            }

            if ($allocation->wasChanged(['ip', 'port'])) {
                DB::afterCommit(static function () use ($allocationId, $serverId): void {
                    try {
                        app(PangolinSyncService::class)->syncForAllocation($allocationId, $serverId);
                    } catch (Throwable $e) {
                        Log::error('[pangolin-sync] allocation sync failed: ' . $e->getMessage(), [
                            'allocation_id' => $allocationId,
                            'server_id' => $serverId,
                        ]);
                        report($e);
                    }
                });
            }
        });

        // Clean up Pangolin resources when an allocation row is deleted directly.
        /** @var WeakMap<Allocation, array{tcp: int|null, udp: int|null}> $deletingAllocations */
        $deletingAllocations = new WeakMap();

        Allocation::deleting(function (Allocation $allocation) use ($deletingAllocations): void {
            if (!$this->tableExists()) {
                return;
            }

            $row = DB::table('pangolin_routes')
                ->where('allocation_id', $allocation->id)
                ->first(['tcp_resource_id', 'udp_resource_id']);

            if ($row !== null && ($row->tcp_resource_id !== null || $row->udp_resource_id !== null)) {
                $deletingAllocations[$allocation] = [
                    'tcp' => $row->tcp_resource_id !== null ? (int) $row->tcp_resource_id : null,
                    'udp' => $row->udp_resource_id !== null ? (int) $row->udp_resource_id : null,
                ];
            }
        });

        Allocation::deleted(function (Allocation $allocation) use ($deletingAllocations): void {
            if (!isset($deletingAllocations[$allocation])) {
                return;
            }

            $ids = $deletingAllocations[$allocation];
            unset($deletingAllocations[$allocation]);

            DB::afterCommit(static function () use ($ids): void {
                try {
                    app(PangolinSyncService::class)->deleteRemoteResources($ids['tcp'], $ids['udp']);
                } catch (Throwable $e) {
                    Log::error('[pangolin-sync] allocation-delete cleanup failed: ' . $e->getMessage(), $ids);
                    report($e);
                }
            });
        });

        // Re-sync affected servers (and auto-provision newly tagged eggs) when egg tags change.
        Egg::saved(function (Egg $egg): void {
            if (!$egg->wasChanged('tags') || !$this->tableExists()) {
                return;
            }

            $eggId = (int) $egg->id;

            DB::afterCommit(static function () use ($eggId): void {
                app(PangolinSyncService::class)->syncForEgg($eggId);
            });
        });

        // Clean up all Pangolin resources when a server is deleted. Because
        // pangolin_routes.server_id uses ON DELETE CASCADE, the database removes
        // the rows without firing PangolinRoute::deleted. Capture the remote
        // resource IDs in `deleting` and delete them after commit.
        /** @var WeakMap<Server, list<array{tcp: int|null, udp: int|null}>> $deletingServers */
        $deletingServers = new WeakMap();

        Server::deleting(function (Server $server) use ($deletingServers): void {
            if (!$this->tableExists()) {
                return;
            }

            $rows = DB::table('pangolin_routes')
                ->where('server_id', $server->id)
                ->get(['tcp_resource_id', 'udp_resource_id']);

            $pairs = [];

            foreach ($rows as $row) {
                if ($row->tcp_resource_id !== null || $row->udp_resource_id !== null) {
                    $pairs[] = [
                        'tcp' => $row->tcp_resource_id !== null ? (int) $row->tcp_resource_id : null,
                        'udp' => $row->udp_resource_id !== null ? (int) $row->udp_resource_id : null,
                    ];
                }
            }

            if ($pairs !== []) {
                $deletingServers[$server] = $pairs;
            }
        });

        Server::deleted(function (Server $server) use ($deletingServers): void {
            if (!isset($deletingServers[$server])) {
                return;
            }

            $pairs = $deletingServers[$server];
            unset($deletingServers[$server]);

            DB::afterCommit(static function () use ($pairs): void {
                $service = app(PangolinSyncService::class);

                foreach ($pairs as $ids) {
                    try {
                        $service->deleteRemoteResources($ids['tcp'], $ids['udp']);
                    } catch (Throwable $e) {
                        Log::error('[pangolin-sync] server-delete cleanup failed: ' . $e->getMessage(), $ids);
                        report($e);
                    }
                }
            });
        });
    }

    private function tableExists(): bool
    {
        static $tableExists = false;

        return $tableExists ?: ($tableExists = Schema::hasTable('pangolin_routes'));
    }

    private function ensurePrimaryRoute(int $serverId): void
    {
        try {
            app(PangolinSyncService::class)->ensurePrimaryRouteForServer($serverId);
        } catch (Throwable $e) {
            Log::error('[pangolin-sync] primary route auto-provision failed: ' . $e->getMessage(), [
                'server_id' => $serverId,
            ]);
            report($e);
        }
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
