<?php

namespace ZiadAbdelati\PangolinSync\Models;

use App\Models\Allocation;
use App\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;
use ZiadAbdelati\PangolinSync\Support\PangolinEndpoint;

/**
 * @property int $id
 * @property int $server_id
 * @property int $allocation_id
 * @property bool $enabled
 * @property int|null $tcp_resource_id
 * @property int|null $tcp_target_id
 * @property int|null $udp_resource_id
 * @property int|null $udp_target_id
 * @property int|null $synced_proxy_port
 * @property string|null $synced_protocols
 * @property string|null $last_error
 * @property Server $server
 * @property Allocation|null $allocation
 * @property-read int|null $effective_port
 * @property-read string $connect_address
 * @property-read bool $is_primary
 * @property-read string $protocols_label
 */
class PangolinRoute extends Model
{
    /**
     * Allows interactive UI actions to run sync synchronously and surface
     * notifications directly without duplicating the model event hook.
     */
    public bool $skipAutoSync = false;

    protected $fillable = [
        'server_id',
        'allocation_id',
        'enabled',
    ];

    protected $casts = [
        'server_id' => 'integer',
        'allocation_id' => 'integer',
        'enabled' => 'boolean',
        'tcp_resource_id' => 'integer',
        'tcp_target_id' => 'integer',
        'udp_resource_id' => 'integer',
        'udp_target_id' => 'integer',
        'synced_proxy_port' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(function (self $route): void {
            if ($route->skipAutoSync) {
                return;
            }

            $id = $route->id;

            DB::afterCommit(static function () use ($id): void {
                try {
                    app(PangolinSyncService::class)->syncById($id);
                } catch (Throwable $e) {
                    Log::error('[pangolin-sync] sync failed: ' . $e->getMessage(), ['route_id' => $id]);
                    report($e);
                }
            });
        });

        static::deleted(function (self $route): void {
            if ($route->skipAutoSync) {
                return;
            }

            $tcpId = $route->tcp_resource_id;
            $udpId = $route->udp_resource_id;

            if ($tcpId === null && $udpId === null) {
                return;
            }

            DB::afterCommit(static function () use ($tcpId, $udpId): void {
                try {
                    app(PangolinSyncService::class)->deleteRemoteResources($tcpId, $udpId);
                } catch (Throwable $e) {
                    Log::error('[pangolin-sync] delete failed: ' . $e->getMessage(), [
                        'tcp_resource_id' => $tcpId,
                        'udp_resource_id' => $udpId,
                    ]);
                    report($e);
                }
            });
        });
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(Allocation::class);
    }

    public function getEffectivePortAttribute(): ?int
    {
        $port = $this->allocation?->port;

        if ($port !== null) {
            return (int) $port;
        }

        return $this->synced_proxy_port;
    }

    public function getConnectAddressAttribute(): string
    {
        return PangolinEndpoint::buildConnectAddress(
            (string) config('pangolin-sync.domain'),
            $this->effective_port,
        );
    }

    public function getIsPrimaryAttribute(): bool
    {
        return $this->server !== null
            && (int) $this->server->allocation_id === (int) $this->allocation_id;
    }

    public function getProtocolsLabelAttribute(): string
    {
        $stored = EggTagResolver::parseStoredProtocols($this->synced_protocols);

        if ($stored !== []) {
            return EggTagResolver::formatProtocols($stored);
        }

        $resolved = EggTagResolver::resolveProtocols(
            $this->server?->egg?->tags,
            (string) config('pangolin-sync.egg_tag', 'pangolin'),
            (string) config('pangolin-sync.default_protocol', 'both'),
        );

        return $resolved !== null ? EggTagResolver::formatProtocols($resolved) : '—';
    }
}
