<?php

namespace ZiadAbdelati\PangolinSync\Models;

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
 * @property string $name
 * @property int|null $proxy_port
 * @property int|null $tcp_resource_id
 * @property int|null $tcp_target_id
 * @property int|null $udp_resource_id
 * @property int|null $udp_target_id
 * @property int|null $synced_proxy_port
 * @property string|null $synced_protocols
 * @property string|null $last_error
 * @property Server $server
 * @property-read string $fqdn
 * @property-read string $connect_address
 * @property-read int|null $effective_proxy_port
 * @property-read string $protocols_label
 */
class PangolinSubdomain extends Model
{
    /**
     * Allows interactive UI actions to run sync synchronously and surface
     * notifications directly without duplicating the model event hook.
     */
    public bool $skipAutoSync = false;

    protected $fillable = [
        'server_id',
        'name',
        'proxy_port',
    ];

    protected $casts = [
        'server_id' => 'integer',
        'proxy_port' => 'integer',
        'tcp_resource_id' => 'integer',
        'tcp_target_id' => 'integer',
        'udp_resource_id' => 'integer',
        'udp_target_id' => 'integer',
        'synced_proxy_port' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(function (self $subdomain): void {
            if ($subdomain->skipAutoSync) {
                return;
            }

            $id = $subdomain->id;

            DB::afterCommit(static function () use ($id): void {
                try {
                    app(PangolinSyncService::class)->syncById($id);
                } catch (Throwable $e) {
                    Log::error('[pangolin-sync] sync failed: ' . $e->getMessage(), ['subdomain_id' => $id]);
                    report($e);
                }
            });
        });

        static::deleted(function (self $subdomain): void {
            if ($subdomain->skipAutoSync) {
                return;
            }

            $tcpId = $subdomain->tcp_resource_id;
            $udpId = $subdomain->udp_resource_id;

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

    public function getFqdnAttribute(): string
    {
        return PangolinEndpoint::buildFqdn(
            $this->name,
            (string) config('pangolin-sync.domain_suffix'),
        );
    }

    public function getEffectiveProxyPortAttribute(): ?int
    {
        if ($this->proxy_port !== null) {
            return $this->proxy_port;
        }

        if ($this->synced_proxy_port !== null) {
            return $this->synced_proxy_port;
        }

        $port = $this->server?->allocation?->port;

        return $port !== null ? (int) $port : null;
    }

    public function getConnectAddressAttribute(): string
    {
        return PangolinEndpoint::buildConnectAddress(
            $this->name,
            (string) config('pangolin-sync.domain_suffix'),
            $this->effective_proxy_port,
        );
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
