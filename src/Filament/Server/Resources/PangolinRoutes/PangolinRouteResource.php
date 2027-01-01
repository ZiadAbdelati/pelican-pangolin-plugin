<?php

namespace ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinRoutes;

use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;
use ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinRoutes\Pages\ListPangolinRoutes;
use ZiadAbdelati\PangolinSync\Models\PangolinRoute;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;
use ZiadAbdelati\PangolinSync\Support\PangolinEndpoint;

class PangolinRouteResource extends Resource
{
    protected static ?string $model = PangolinRoute::class;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-route';

    // Place the nav item just above "Settings" (sort 11) in the server panel.
    protected static ?int $navigationSort = 10;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['allocation', 'server.egg']);
    }

    public static function canAccess(): bool
    {
        /** @var Server|null $server */
        $server = Filament::getTenant();

        if ($server === null || !parent::canAccess()) {
            return false;
        }

        $user = Filament::auth()->user();

        if (
            $user === null
            || (!$user->can('allocation.read', $server) && !$user->can('allocation.update', $server))
        ) {
            return false;
        }

        // Always allow viewing/managing existing routes even if the egg tag was
        // later removed or allocations changed.
        if (PangolinRoute::where('server_id', $server->id)->exists()) {
            return true;
        }

        return static::hasMatchingEggTag($server) && static::hasAnyValidAllocation($server);
    }

    public static function canCreate(): bool
    {
        /** @var Server|null $server */
        $server = Filament::getTenant();

        return $server !== null
            && static::canModify($server)
            && (static::hasMatchingEggTag($server) || PangolinRoute::where('server_id', $server->id)->exists())
            && static::availableAllocationOptions($server) !== [];
    }

    public static function canEdit(Model $record): bool
    {
        /** @var Server|null $server */
        $server = Filament::getTenant();

        return $server !== null && static::canModify($server);
    }

    public static function canDelete(Model $record): bool
    {
        /** @var Server|null $server */
        $server = Filament::getTenant();

        return $server !== null
            && $record instanceof PangolinRoute
            && !$record->is_primary
            && static::canModify($server);
    }

    private static function canModify(Server $server): bool
    {
        return Filament::auth()->user()?->can('allocation.update', $server) ?? false;
    }

    private static function hasAnyValidAllocation(Server $server): bool
    {
        $allocations = DB::table('allocations')
            ->where('server_id', $server->id)
            ->get(['ip', 'port']);

        foreach ($allocations as $allocation) {
            if (PangolinEndpoint::isValidAllocation(
                $allocation->ip !== null ? (string) $allocation->ip : null,
                $allocation->port !== null ? (int) $allocation->port : null,
            )) {
                return true;
            }
        }

        return false;
    }

    private static function hasMatchingEggTag(Server $server): bool
    {
        $server->loadMissing('egg');

        return EggTagResolver::matches(
            $server->egg?->tags,
            (string) config('pangolin-sync.egg_tag', 'pangolin'),
        );
    }

    /**
     * @return array<int, string>
     */
    public static function availableAllocationOptions(Server $server): array
    {
        $existingIds = DB::table('pangolin_routes')
            ->where('server_id', $server->id)
            ->pluck('allocation_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $allocations = DB::table('allocations')
            ->where('server_id', $server->id)
            ->orderBy('port')
            ->get(['id', 'ip', 'port']);

        $domain = (string) config('pangolin-sync.domain');
        $options = [];

        foreach ($allocations as $allocation) {
            $id = (int) $allocation->id;
            if (in_array($id, $existingIds, true)) {
                continue;
            }

            $ip = $allocation->ip !== null ? (string) $allocation->ip : null;
            $port = $allocation->port !== null ? (int) $allocation->port : null;

            if (!PangolinEndpoint::isValidAllocation($ip, $port)) {
                continue;
            }

            $address = PangolinEndpoint::buildConnectAddress($domain, $port);
            $role = $id === (int) $server->allocation_id
                ? ' — ' . trans('pangolin-sync::strings.role_primary')
                : '';

            $options[$id] = sprintf('%s%s (%s:%d)', $address, $role, (string) $ip, (int) $port);
        }

        return $options;
    }

    public static function getNavigationLabel(): string
    {
        return trans('pangolin-sync::strings.nav_label');
    }

    public static function getModelLabel(): string
    {
        return trans('pangolin-sync::strings.route');
    }

    public static function getPluralModelLabel(): string
    {
        return trans('pangolin-sync::strings.nav_label');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('allocation_id')
                ->label(trans('pangolin-sync::strings.allocation'))
                ->helperText(trans('pangolin-sync::strings.allocation_help'))
                ->options(function (): array {
                    /** @var Server|null $server */
                    $server = Filament::getTenant();

                    return $server !== null ? static::availableAllocationOptions($server) : [];
                })
                ->required()
                ->native(false)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('connect_address')
                    ->label(trans('pangolin-sync::strings.connect_address'))
                    ->state(fn (PangolinRoute $record) => $record->connect_address)
                    ->weight(FontWeight::SemiBold)
                    ->icon('tabler-copy')
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->copyMessage(trans('pangolin-sync::strings.copied'))
                    ->tooltip(trans('pangolin-sync::strings.copy_tooltip')),
                TextColumn::make('role')
                    ->label(trans('pangolin-sync::strings.allocation_role'))
                    ->badge()
                    ->state(fn (PangolinRoute $record) => $record->is_primary
                        ? trans('pangolin-sync::strings.role_primary')
                        : trans('pangolin-sync::strings.role_additional'))
                    ->color(fn (PangolinRoute $record) => $record->is_primary ? 'info' : 'gray'),
                TextColumn::make('synced_protocols')
                    ->label(trans('pangolin-sync::strings.protocols'))
                    ->badge()
                    ->state(fn (PangolinRoute $record) => $record->protocols_label),
                TextColumn::make('status')
                    ->label(trans('pangolin-sync::strings.status'))
                    ->badge()
                    ->state(function (PangolinRoute $record): string {
                        if ($record->last_error !== null && $record->last_error !== '') {
                            return trans('pangolin-sync::strings.status_error');
                        }

                        if (!$record->enabled) {
                            return trans('pangolin-sync::strings.status_disabled');
                        }

                        if ($record->tcp_resource_id !== null || $record->udp_resource_id !== null) {
                            return trans('pangolin-sync::strings.status_active');
                        }

                        return trans('pangolin-sync::strings.status_pending');
                    })
                    ->color(function (PangolinRoute $record): string {
                        if ($record->last_error !== null && $record->last_error !== '') {
                            return 'danger';
                        }

                        if (!$record->enabled) {
                            return 'gray';
                        }

                        if ($record->tcp_resource_id !== null || $record->udp_resource_id !== null) {
                            return 'success';
                        }

                        return 'warning';
                    })
                    ->tooltip(fn (PangolinRoute $record) => $record->last_error),
                ToggleColumn::make('enabled')
                    ->label(trans('pangolin-sync::strings.enabled'))
                    ->disabled(function (): bool {
                        /** @var Server|null $server */
                        $server = Filament::getTenant();

                        return $server === null || !static::canModify($server);
                    })
                    ->updateStateUsing(function (PangolinRoute $record, bool $state): bool {
                        /** @var Server|null $server */
                        $server = Filament::getTenant();
                        if ($server === null || !static::canModify($server)) {
                            return (bool) $record->enabled;
                        }

                        $record->skipAutoSync = true;
                        $record->enabled = $state;
                        $record->save();

                        static::syncRecordWithNotification($record, $state);

                        return (bool) $record->refresh()->enabled;
                    }),
            ])
            ->recordActions([
                Action::make('resync')
                    ->label(trans('pangolin-sync::strings.resync'))
                    ->icon('tabler-refresh')
                    ->visible(fn (PangolinRoute $record) => $record->enabled)
                    ->authorize(fn (PangolinRoute $record) => static::canEdit($record))
                    ->action(fn (PangolinRoute $record) => static::syncRecordWithNotification($record, true)),
                DeleteAction::make()
                    ->label(trans('pangolin-sync::strings.remove'))
                    ->visible(fn (PangolinRoute $record) => !$record->is_primary)
                    ->authorize(fn (PangolinRoute $record) => static::canDelete($record))
                    ->using(function (PangolinRoute $record): bool {
                        $tcpId = $record->tcp_resource_id;
                        $udpId = $record->udp_resource_id;

                        $record->skipAutoSync = true;
                        $deleted = (bool) $record->delete();

                        if ($deleted) {
                            static::deleteRemoteWithNotification($tcpId, $udpId);
                        }

                        return $deleted;
                    }),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label(trans('pangolin-sync::strings.add_allocation'))
                    ->createAnother(false)
                    ->authorize(fn () => static::canCreate())
                    ->disabled(function (): bool {
                        /** @var Server|null $server */
                        $server = Filament::getTenant();

                        return $server === null || static::availableAllocationOptions($server) === [];
                    })
                    ->successNotification(null)
                    ->using(function (array $data): PangolinRoute {
                        /** @var Server $server */
                        $server = Filament::getTenant();
                        $allocationId = (int) ($data['allocation_id'] ?? 0);

                        $available = static::availableAllocationOptions($server);
                        if (!array_key_exists($allocationId, $available)) {
                            throw new \InvalidArgumentException('Selected allocation is not available for this server.');
                        }

                        $record = new PangolinRoute();
                        $record->skipAutoSync = true;
                        $record->fill([
                            'server_id' => $server->id,
                            'allocation_id' => $allocationId,
                            'enabled' => true,
                        ]);
                        $record->save();

                        static::syncRecordWithNotification($record, true);

                        return $record->refresh();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPangolinRoutes::route('/'),
        ];
    }

    private static function syncRecordWithNotification(PangolinRoute $record, bool $enabled): void
    {
        try {
            app(PangolinSyncService::class)->syncById($record->id);

            Notification::make()
                ->title($enabled
                    ? trans('pangolin-sync::strings.notifications.sync_succeeded')
                    : trans('pangolin-sync::strings.notifications.disabled_succeeded'))
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title(trans('pangolin-sync::strings.notifications.sync_failed'))
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();
        }
    }

    private static function deleteRemoteWithNotification(?int $tcpId, ?int $udpId): void
    {
        try {
            app(PangolinSyncService::class)->deleteRemoteResources($tcpId, $udpId);
        } catch (Throwable $e) {
            Notification::make()
                ->title(trans('pangolin-sync::strings.notifications.delete_failed'))
                ->body($e->getMessage())
                ->warning()
                ->persistent()
                ->send();
        }
    }
}
