<?php

namespace ZiadAbdelati\PangolinSync\Filament\Admin\Resources\Servers\RelationManagers;

use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Throwable;
use ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinRoutes\PangolinRouteResource;
use ZiadAbdelati\PangolinSync\Models\PangolinRoute;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;

/**
 * @method Server getOwnerRecord()
 */
class PangolinRouteRelationManager extends RelationManager
{
    protected static string $relationship = 'pangolinRoutes';

    protected static ?string $title = 'Pangolin Proxy';

    protected static string|\BackedEnum|null $icon = 'tabler-route';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (!parent::canViewForRecord($ownerRecord, $pageClass)) {
            return false;
        }

        if (!$ownerRecord instanceof Server) {
            return false;
        }

        return static::hasMatchingEggTag($ownerRecord)
            || $ownerRecord->pangolinRoutes()->exists();
    }

    private static function hasMatchingEggTag(Server $server): bool
    {
        $server->loadMissing('egg');

        return EggTagResolver::matches(
            $server->egg?->tags,
            (string) config('pangolin-sync.egg_tag', 'pangolin'),
        );
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('allocation_id')
                ->label(trans('pangolin-sync::strings.allocation'))
                ->helperText(trans('pangolin-sync::strings.allocation_help'))
                ->options(function (): array {
                    /** @var Server $server */
                    $server = $this->getOwnerRecord();

                    return PangolinRouteResource::availableAllocationOptions($server);
                })
                ->required()
                ->native(false)
                ->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['allocation', 'server.egg']))
            ->columns([
                TextColumn::make('connect_address')
                    ->label(trans('pangolin-sync::strings.connect_address'))
                    ->state(fn (PangolinRoute $record) => $record->connect_address)
                    ->copyable(),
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
                TextColumn::make('resources')
                    ->label(trans('pangolin-sync::strings.resources'))
                    ->state(function (PangolinRoute $record): string {
                        $parts = [];
                        if ($record->tcp_resource_id !== null) {
                            $parts[] = 'TCP #' . $record->tcp_resource_id;
                        }
                        if ($record->udp_resource_id !== null) {
                            $parts[] = 'UDP #' . $record->udp_resource_id;
                        }

                        return $parts !== [] ? implode(', ', $parts) : '—';
                    }),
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
                    ->updateStateUsing(function (PangolinRoute $record, bool $state): bool {
                        $record->skipAutoSync = true;
                        $record->enabled = $state;
                        $record->save();

                        $this->syncRecordWithNotification($record, $state);

                        return (bool) $record->refresh()->enabled;
                    }),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label(trans('pangolin-sync::strings.add_allocation'))
                    ->createAnother(false)
                    ->disabled(function (): bool {
                        /** @var Server $server */
                        $server = $this->getOwnerRecord();

                        return (!static::hasMatchingEggTag($server) && !$server->pangolinRoutes()->exists())
                            || PangolinRouteResource::availableAllocationOptions($server) === [];
                    })
                    ->successNotification(null)
                    ->using(function (array $data): PangolinRoute {
                        /** @var Server $server */
                        $server = $this->getOwnerRecord();
                        $allocationId = (int) ($data['allocation_id'] ?? 0);

                        $available = PangolinRouteResource::availableAllocationOptions($server);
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

                        $this->syncRecordWithNotification($record, true);

                        return $record->refresh();
                    }),
            ])
            ->recordActions([
                Action::make('resync')
                    ->label(trans('pangolin-sync::strings.resync'))
                    ->icon('tabler-refresh')
                    ->visible(fn (PangolinRoute $record) => $record->enabled)
                    ->action(fn (PangolinRoute $record) => $this->syncRecordWithNotification($record, true)),
                DeleteAction::make()
                    ->label(trans('pangolin-sync::strings.remove'))
                    ->visible(fn (PangolinRoute $record) => !$record->is_primary)
                    ->using(function (PangolinRoute $record): bool {
                        $tcpId = $record->tcp_resource_id;
                        $udpId = $record->udp_resource_id;

                        $record->skipAutoSync = true;
                        $deleted = (bool) $record->delete();

                        if ($deleted) {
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

                        return $deleted;
                    }),
            ]);
    }

    private function syncRecordWithNotification(PangolinRoute $record, bool $enabled): void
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
}
