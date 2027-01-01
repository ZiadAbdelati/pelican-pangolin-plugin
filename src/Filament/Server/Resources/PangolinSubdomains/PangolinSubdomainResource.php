<?php

namespace ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinSubdomains;

use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Throwable;
use ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinSubdomains\Pages\ListPangolinSubdomains;
use ZiadAbdelati\PangolinSync\Models\PangolinSubdomain;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;
use ZiadAbdelati\PangolinSync\Support\PangolinEndpoint;

class PangolinSubdomainResource extends Resource
{
    protected static ?string $model = PangolinSubdomain::class;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-route';

    // Place the nav item just above "Settings" (sort 11) in the server panel.
    protected static ?int $navigationSort = 10;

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

        // Always allow viewing/removing an existing subdomain even if the egg
        // tag was later removed or the allocation became a wildcard IP.
        if (PangolinSubdomain::where('server_id', $server->id)->exists()) {
            return true;
        }

        return static::hasMatchingEggTag($server) && static::hasValidAllocation($server);
    }

    public static function canCreate(): bool
    {
        /** @var Server|null $server */
        $server = Filament::getTenant();

        return $server !== null
            && static::canModify($server)
            && static::hasMatchingEggTag($server)
            && static::hasValidAllocation($server);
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

        return $server !== null && static::canModify($server);
    }

    private static function canModify(Server $server): bool
    {
        return Filament::auth()->user()?->can('allocation.update', $server) ?? false;
    }

    private static function hasValidAllocation(Server $server): bool
    {
        return PangolinEndpoint::isValidAllocation(
            $server->allocation?->ip,
            $server->allocation?->port !== null ? (int) $server->allocation->port : null,
        );
    }

    private static function hasMatchingEggTag(Server $server): bool
    {
        return EggTagResolver::matches(
            $server->egg?->tags,
            (string) config('pangolin-sync.egg_tag', 'pangolin'),
        );
    }

    public static function getNavigationLabel(): string
    {
        return trans('pangolin-sync::strings.nav_label');
    }

    public static function getModelLabel(): string
    {
        return trans('pangolin-sync::strings.subdomain');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label(trans('pangolin-sync::strings.subdomain'))
                ->required()
                ->maxLength(63)
                ->regex('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/')
                ->dehydrateStateUsing(fn (?string $state) => $state !== null ? strtolower(trim($state)) : null)
                ->helperText(trans('pangolin-sync::strings.subdomain_help'))
                ->suffix(function () {
                    $suffix = ltrim(trim((string) config('pangolin-sync.domain_suffix')), '.');

                    return $suffix !== '' ? '.' . $suffix : '';
                })
                ->unique(ignoreRecord: true)
                ->columnSpanFull(),
            TextInput::make('proxy_port')
                ->label(trans('pangolin-sync::strings.proxy_port'))
                ->integer()
                ->minValue(1)
                ->maxValue(65535)
                ->nullable()
                ->placeholder(function () {
                    /** @var Server|null $server */
                    $server = Filament::getTenant();
                    $port = $server?->allocation?->port;

                    return $port !== null ? (string) $port : '';
                })
                ->helperText(function () {
                    /** @var Server|null $server */
                    $server = Filament::getTenant();
                    $port = $server?->allocation?->port;

                    return $port !== null
                        ? trans('pangolin-sync::strings.proxy_port_help', ['port' => $port])
                        : trans('pangolin-sync::strings.proxy_port_help_generic');
                })
                ->dehydrateStateUsing(fn ($state) => $state === '' || $state === null ? null : (int) $state)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(trans('pangolin-sync::strings.connect_address'))
                    ->state(fn (PangolinSubdomain $record) => $record->connect_address)
                    ->weight(FontWeight::SemiBold)
                    ->icon('tabler-copy')
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->copyMessage(trans('pangolin-sync::strings.copied'))
                    ->tooltip(trans('pangolin-sync::strings.copy_tooltip')),
                TextColumn::make('synced_protocols')
                    ->label(trans('pangolin-sync::strings.protocols'))
                    ->badge()
                    ->state(fn (PangolinSubdomain $record) => $record->protocols_label),
                TextColumn::make('status')
                    ->label(trans('pangolin-sync::strings.status'))
                    ->badge()
                    ->state(function (PangolinSubdomain $record): string {
                        if ($record->last_error !== null && $record->last_error !== '') {
                            return trans('pangolin-sync::strings.status_error');
                        }

                        if ($record->tcp_resource_id !== null || $record->udp_resource_id !== null) {
                            return trans('pangolin-sync::strings.status_synced');
                        }

                        return trans('pangolin-sync::strings.status_pending');
                    })
                    ->color(function (PangolinSubdomain $record): string {
                        if ($record->last_error !== null && $record->last_error !== '') {
                            return 'danger';
                        }

                        if ($record->tcp_resource_id !== null || $record->udp_resource_id !== null) {
                            return 'success';
                        }

                        return 'warning';
                    })
                    ->tooltip(fn (PangolinSubdomain $record) => $record->last_error),
            ])
            ->recordActions([
                Action::make('resync')
                    ->label(trans('pangolin-sync::strings.resync'))
                    ->icon('tabler-refresh')
                    ->authorize(fn (PangolinSubdomain $record) => static::canEdit($record))
                    ->action(fn (PangolinSubdomain $record) => static::syncRecordWithNotification($record)),
                EditAction::make()
                    ->authorize(fn (PangolinSubdomain $record) => static::canEdit($record))
                    ->successNotification(null)
                    ->using(function (PangolinSubdomain $record, array $data): PangolinSubdomain {
                        $record->skipAutoSync = true;
                        $record->fill($data);
                        $record->save();

                        static::syncRecordWithNotification($record);

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->authorize(fn (PangolinSubdomain $record) => static::canDelete($record))
                    ->using(function (PangolinSubdomain $record): bool {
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
                    ->authorize(fn () => static::canCreate())
                    ->disabled(fn () => PangolinSubdomain::where('server_id', Filament::getTenant()->id)->exists())
                    ->successNotification(null)
                    ->using(function (array $data): PangolinSubdomain {
                        /** @var Server $server */
                        $server = Filament::getTenant();

                        $record = new PangolinSubdomain();
                        $record->skipAutoSync = true;
                        $record->fill([
                            'server_id' => $server->id,
                            'name' => $data['name'],
                            'proxy_port' => $data['proxy_port'] ?? null,
                        ]);
                        $record->save();

                        static::syncRecordWithNotification($record);

                        return $record->refresh();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPangolinSubdomains::route('/'),
        ];
    }

    private static function syncRecordWithNotification(PangolinSubdomain $record): void
    {
        try {
            app(PangolinSyncService::class)->syncById($record->id);

            Notification::make()
                ->title(trans('pangolin-sync::strings.notifications.sync_succeeded'))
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
