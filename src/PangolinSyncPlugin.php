<?php

namespace ZiadAbdelati\PangolinSync;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Support\Facades\Artisan;
use Throwable;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;
use ZiadAbdelati\PangolinSync\Support\NodeSiteResolver;

class PangolinSyncPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'pangolin-sync';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverResources(
            plugin_path($this->getId(), "src/Filament/$id/Resources"),
            "ZiadAbdelati\\PangolinSync\\Filament\\$id\\Resources",
        );
        $panel->discoverPages(
            plugin_path($this->getId(), "src/Filament/$id/Pages"),
            "ZiadAbdelati\\PangolinSync\\Filament\\$id\\Pages",
        );
    }

    public function boot(Panel $panel): void {}

    /**
     * Prefills the settings form with the values currently in use. Required by
     * HasPluginSettings as of Panel v1.0.0-beta36.
     *
     * @return array<string, mixed>
     */
    public function getSettingsFormData(): array
    {
        return [
            'api_url' => config('pangolin-sync.api_url'),
            'api_key' => config('pangolin-sync.api_key'),
            'org_id' => config('pangolin-sync.org_id'),
            'site_id' => config('pangolin-sync.site_id'),
            'node_site_map' => NodeSiteResolver::toFormState(config('pangolin-sync.node_site_map')),
            'domain_suffix' => config('pangolin-sync.domain_suffix'),
            'egg_tag' => config('pangolin-sync.egg_tag', 'pangolin'),
            'default_protocol' => config('pangolin-sync.default_protocol', 'both'),
        ];
    }

    public function getSettingsForm(): array
    {
        return [
            TextInput::make('api_url')
                ->label(trans('pangolin-sync::strings.settings.api_url'))
                ->helperText(trans('pangolin-sync::strings.settings.api_url_help'))
                ->placeholder('https://api.example.com')
                ->url()
                ->required()
                ->default(fn () => config('pangolin-sync.api_url')),
            TextInput::make('api_key')
                ->label(trans('pangolin-sync::strings.settings.api_key'))
                ->helperText(trans('pangolin-sync::strings.settings.api_key_help'))
                ->password()
                ->revealable()
                ->required(fn () => empty(config('pangolin-sync.api_key')))
                ->default(fn () => config('pangolin-sync.api_key')),
            TextInput::make('org_id')
                ->label(trans('pangolin-sync::strings.settings.org_id'))
                ->helperText(trans('pangolin-sync::strings.settings.org_id_help'))
                ->placeholder('my-org')
                ->required()
                ->default(fn () => config('pangolin-sync.org_id')),
            TextInput::make('site_id')
                ->label(trans('pangolin-sync::strings.settings.site_id'))
                ->helperText(trans('pangolin-sync::strings.settings.site_id_help'))
                ->placeholder('1')
                ->integer()
                ->minValue(1)
                ->required()
                ->default(fn () => config('pangolin-sync.site_id')),
            KeyValue::make('node_site_map')
                ->label(trans('pangolin-sync::strings.settings.node_site_map'))
                ->helperText(trans('pangolin-sync::strings.settings.node_site_map_help'))
                ->keyLabel(trans('pangolin-sync::strings.settings.node_id_label'))
                ->valueLabel(trans('pangolin-sync::strings.settings.site_id_label'))
                ->default(fn () => NodeSiteResolver::toFormState(config('pangolin-sync.node_site_map'))),
            TextInput::make('domain_suffix')
                ->label(trans('pangolin-sync::strings.settings.domain_suffix'))
                ->helperText(trans('pangolin-sync::strings.settings.domain_suffix_help'))
                ->placeholder('.play.example.com')
                ->required()
                ->regex('/^\.?[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i')
                ->default(fn () => config('pangolin-sync.domain_suffix')),
            TextInput::make('egg_tag')
                ->label(trans('pangolin-sync::strings.settings.egg_tag'))
                ->helperText(trans('pangolin-sync::strings.settings.egg_tag_help'))
                ->placeholder('pangolin')
                ->default(fn () => config('pangolin-sync.egg_tag', 'pangolin')),
            Select::make('default_protocol')
                ->label(trans('pangolin-sync::strings.settings.default_protocol'))
                ->helperText(trans('pangolin-sync::strings.settings.default_protocol_help'))
                ->options([
                    'both' => trans('pangolin-sync::strings.settings.protocol_both'),
                    'udp' => trans('pangolin-sync::strings.settings.protocol_udp'),
                    'tcp' => trans('pangolin-sync::strings.settings.protocol_tcp'),
                ])
                ->required()
                ->default(fn () => config('pangolin-sync.default_protocol', 'both')),
        ];
    }

    public function saveSettings(array $data): void
    {
        $apiUrl = rtrim(trim((string) ($data['api_url'] ?? '')), '/');
        $incomingKey = trim((string) ($data['api_key'] ?? ''));
        $apiKey = $incomingKey !== '' ? $incomingKey : (string) config('pangolin-sync.api_key');
        $orgId = trim((string) ($data['org_id'] ?? ''));
        $siteId = isset($data['site_id']) && trim((string) $data['site_id']) !== ''
            ? (int) $data['site_id']
            : null;
        $nodeSiteMap = NodeSiteResolver::serializeMap(
            is_array($data['node_site_map'] ?? null) ? $data['node_site_map'] : [],
        );

        $suffix = ltrim(trim((string) ($data['domain_suffix'] ?? '')), '.');
        $suffix = $suffix !== '' ? '.' . $suffix : '';

        $eggTag = EggTagResolver::normalizeTag((string) ($data['egg_tag'] ?? ''));
        $defaultProtocol = strtolower(trim((string) ($data['default_protocol'] ?? 'both')));
        if (!in_array($defaultProtocol, ['both', 'tcp', 'udp'], true)) {
            $defaultProtocol = 'both';
        }

        $this->writeToEnvironment([
            'PANGOLIN_API_URL' => $apiUrl,
            'PANGOLIN_API_KEY' => $apiKey,
            'PANGOLIN_ORG_ID' => $orgId,
            'PANGOLIN_SITE_ID' => $siteId !== null ? (string) $siteId : '',
            'PANGOLIN_NODE_SITE_MAP' => $nodeSiteMap,
            'PANGOLIN_DOMAIN_SUFFIX' => $suffix,
            'PANGOLIN_EGG_TAG' => $eggTag,
            'PANGOLIN_DEFAULT_PROTOCOL' => $defaultProtocol,
        ]);

        try {
            Artisan::call('config:clear');
        } catch (Throwable $e) {
            report($e);
        }

        config([
            'pangolin-sync.api_url' => $apiUrl,
            'pangolin-sync.api_key' => $apiKey,
            'pangolin-sync.org_id' => $orgId,
            'pangolin-sync.site_id' => $siteId,
            'pangolin-sync.node_site_map' => $nodeSiteMap,
            'pangolin-sync.domain_suffix' => $suffix,
            'pangolin-sync.egg_tag' => $eggTag,
            'pangolin-sync.default_protocol' => $defaultProtocol,
        ]);

        $service = app(PangolinSyncService::class);

        try {
            $service->verifyConnection();
        } catch (Throwable $e) {
            Notification::make()
                ->title(trans('pangolin-sync::strings.notifications.connection_failed'))
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $summary = $service->syncAll();

        if ($summary['failed'] > 0) {
            Notification::make()
                ->title(trans('pangolin-sync::strings.notifications.settings_saved_with_errors'))
                ->body(
                    trans('pangolin-sync::strings.notifications.synced_body', [
                        'synced' => $summary['synced'],
                        'total' => $summary['total'],
                    ]) . ' ' . ($summary['errors'][0] ?? ''),
                )
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()
            ->title(trans('pangolin-sync::strings.notifications.settings_saved'))
            ->body(trans('pangolin-sync::strings.notifications.synced_body', [
                'synced' => $summary['synced'],
                'total' => $summary['total'],
            ]))
            ->success()
            ->send();
    }
}
