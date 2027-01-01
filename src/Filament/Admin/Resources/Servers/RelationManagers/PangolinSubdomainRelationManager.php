<?php

namespace ZiadAbdelati\PangolinSync\Filament\Admin\Resources\Servers\RelationManagers;

use App\Models\Server;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Throwable;
use ZiadAbdelati\PangolinSync\Models\PangolinSubdomain;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;

class PangolinSubdomainRelationManager extends RelationManager
{
    protected static string $relationship = 'pangolinSubdomains';

    protected static ?string $title = 'Pangolin Proxy';

    public function form(Schema $schema): Schema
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
                    /** @var Server $server */
                    $server = $this->getOwnerRecord();
                    $port = $server->allocation?->port;

                    return $port !== null ? (string) $port : '';
                })
                ->helperText(function () {
                    /** @var Server $server */
                    $server = $this->getOwnerRecord();
                    $port = $server->allocation?->port;

                    return $port !== null
                        ? trans('pangolin-sync::strings.proxy_port_help', ['port' => $port])
                        : trans('pangolin-sync::strings.proxy_port_help_generic');
                })
                ->dehydrateStateUsing(fn ($state) => $state === '' || $state === null ? null : (int) $state)
                ->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(trans('pangolin-sync::strings.connect_address'))
                    ->state(fn (PangolinSubdomain $record) => $record->connect_address)
                    ->copyable(),
                TextColumn::make('synced_protocols')
                    ->label(trans('pangolin-sync::strings.protocols'))
                    ->badge()
                    ->state(fn (PangolinSubdomain $record) => $record->protocols_label),
                TextColumn::make('resources')
                    ->label(trans('pangolin-sync::strings.resources'))
                    ->state(function (PangolinSubdomain $record): string {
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
            ->headerActions([
                CreateAction::make()
                    ->disabled(fn () => $this->getOwnerRecord()->pangolinSubdomains()->exists())
                    ->successNotification(null)
                    ->using(function (array $data): PangolinSubdomain {
                        /** @var Server $server */
                        $server = $this->getOwnerRecord();

                        $record = new PangolinSubdomain();
                        $record->skipAutoSync = true;
                        $record->fill([
                            'server_id' => $server->id,
                            'name' => $data['name'],
                            'proxy_port' => $data['proxy_port'] ?? null,
                        ]);
                        $record->save();

                        $this->syncRecordWithNotification($record);

                        return $record->refresh();
                    }),
            ])
            ->recordActions([
                Action::make('resync')
                    ->label(trans('pangolin-sync::strings.resync'))
                    ->icon('tabler-refresh')
                    ->action(fn (PangolinSubdomain $record) => $this->syncRecordWithNotification($record)),
                EditAction::make()
                    ->successNotification(null)
                    ->using(function (PangolinSubdomain $record, array $data): PangolinSubdomain {
                        $record->skipAutoSync = true;
                        $record->fill($data);
                        $record->save();

                        $this->syncRecordWithNotification($record);

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->using(function (PangolinSubdomain $record): bool {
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

    private function syncRecordWithNotification(PangolinSubdomain $record): void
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
}
