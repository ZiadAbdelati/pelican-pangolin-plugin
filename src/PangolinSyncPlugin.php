<?php

namespace ZiadAbdelati\PangolinSync;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;
use ZiadAbdelati\PangolinSync\Services\PangolinSyncService;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;
use ZiadAbdelati\PangolinSync\Support\NodeSiteResolver;
use ZiadAbdelati\PangolinSync\Support\PangolinEndpoint;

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
        $siteId = config('pangolin-sync.site_id');

        return [
            'api_url' => config('pangolin-sync.api_url'),
            'api_key' => config('pangolin-sync.api_key'),
            'org_id' => config('pangolin-sync.org_id'),
            'site_id' => $siteId !== null ? (string) $siteId : null,
            'node_site_map' => NodeSiteResolver::toRepeaterState(config('pangolin-sync.node_site_map')),
            'label_ids' => array_map('strval', PangolinEndpoint::parseLabelIds(config('pangolin-sync.label_ids'))),
            'domain' => config('pangolin-sync.domain'),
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
                ->live(onBlur: true)
                ->default(fn () => config('pangolin-sync.api_url')),
            TextInput::make('api_key')
                ->label(trans('pangolin-sync::strings.settings.api_key'))
                ->helperText(trans('pangolin-sync::strings.settings.api_key_help'))
                ->password()
                ->revealable()
                ->required(fn () => empty(config('pangolin-sync.api_key')))
                ->live(onBlur: true)
                ->default(fn () => config('pangolin-sync.api_key')),
            TextInput::make('org_id')
                ->label(trans('pangolin-sync::strings.settings.org_id'))
                ->helperText(trans('pangolin-sync::strings.settings.org_id_help'))
                ->placeholder('my-org')
                ->required()
                ->live(onBlur: true)
                ->default(fn () => config('pangolin-sync.org_id')),
            Select::make('site_id')
                ->label(trans('pangolin-sync::strings.settings.site_id'))
                ->options(fn (Get $get): array => $this->resolveSiteOptions($get))
                ->searchable()
                ->native(false)
                ->placeholder(fn (Get $get): string => $this->resolveSitePlaceholder($get))
                ->helperText(fn (Get $get): string => $this->resolveSiteHelperText($get))
                ->required(fn (Get $get): bool => $this->resolveSiteOptions($get) !== [])
                ->default(function () {
                    $siteId = config('pangolin-sync.site_id');

                    return $siteId !== null ? (string) $siteId : null;
                }),
            Repeater::make('node_site_map')
                ->label(trans('pangolin-sync::strings.settings.node_site_map'))
                ->helperText(trans('pangolin-sync::strings.settings.node_site_map_help'))
                ->addActionLabel(trans('pangolin-sync::strings.settings.add_node_override'))
                ->defaultItems(0)
                ->columns(2)
                ->schema([
                    Select::make('node_id')
                        ->label(trans('pangolin-sync::strings.settings.node_id_label'))
                        ->options(fn (): array => $this->pelicanNodeOptions())
                        ->searchable()
                        ->native(false)
                        ->required(),
                    Select::make('site_id')
                        ->label(trans('pangolin-sync::strings.settings.site_id_label'))
                        ->options(fn (Get $get): array => $this->resolveSiteOptions($get, '../../'))
                        ->searchable()
                        ->native(false)
                        ->required(),
                ])
                ->default(fn () => NodeSiteResolver::toRepeaterState(config('pangolin-sync.node_site_map'))),
            Select::make('label_ids')
                ->label(trans('pangolin-sync::strings.settings.label_ids'))
                ->multiple()
                ->searchable()
                ->native(false)
                ->options(fn (Get $get): array => $this->resolveLabelOptions($get))
                ->placeholder(fn (Get $get): string => $this->resolveLabelPlaceholder($get))
                ->helperText(fn (Get $get): string => $this->resolveLabelHelperText($get))
                ->default(fn (): array => array_map('strval', PangolinEndpoint::parseLabelIds(config('pangolin-sync.label_ids')))),
            TextInput::make('domain')
                ->label(trans('pangolin-sync::strings.settings.domain'))
                ->helperText(trans('pangolin-sync::strings.settings.domain_help'))
                ->placeholder('play.example.com')
                ->required()
                ->regex('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i')
                ->default(fn () => config('pangolin-sync.domain')),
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
        $previousLabelIds = PangolinEndpoint::parseLabelIds(config('pangolin-sync.label_ids'));
        $labelIds = PangolinEndpoint::serializeLabelIds($data['label_ids'] ?? []);
        $newLabelIds = PangolinEndpoint::parseLabelIds($labelIds);
        $removedLabelIds = array_values(array_diff($previousLabelIds, $newLabelIds));

        $domain = PangolinEndpoint::normalizeDomain((string) ($data['domain'] ?? ''));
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
            'PANGOLIN_LABEL_IDS' => $labelIds,
            'PANGOLIN_DOMAIN' => $domain,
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
            'pangolin-sync.label_ids' => $labelIds,
            'pangolin-sync.domain' => $domain,
            'pangolin-sync.egg_tag' => $eggTag,
            'pangolin-sync.default_protocol' => $defaultProtocol,
        ]);

        $service = app(PangolinSyncService::class);

        try {
            $verification = $service->verifyConnection();
        } catch (Throwable $e) {
            Notification::make()
                ->title(trans('pangolin-sync::strings.notifications.connection_failed'))
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        if ($siteId === null && $nodeSiteMap === '') {
            Notification::make()
                ->title(trans('pangolin-sync::strings.notifications.connected_select_site'))
                ->body(trans('pangolin-sync::strings.notifications.connected_select_site_body', [
                    'sites' => $verification['sites'],
                ]))
                ->info()
                ->persistent()
                ->send();

            return;
        }

        $summary = $service->syncAll($removedLabelIds);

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

    /**
     * @return array{options: array<string, string>, error: string|null}
     */
    private function fetchSitesForForm(Get $get, string $prefix = ''): array
    {
        $apiUrl = $get($prefix . 'api_url');
        $apiKey = $get($prefix . 'api_key');
        $orgId = $get($prefix . 'org_id');

        return app(PangolinSyncService::class)->fetchSiteOptions(
            is_string($apiUrl) ? $apiUrl : null,
            is_string($apiKey) ? $apiKey : null,
            is_string($orgId) ? $orgId : null,
        );
    }

    /**
     * @return array<string, string>
     */
    private function resolveSiteOptions(Get $get, string $prefix = ''): array
    {
        $fetched = $this->fetchSitesForForm($get, $prefix);
        $options = $fetched['options'];

        // Preserve any already-saved site IDs so a temporary Pangolin outage
        // does not clear stored selections when opening the settings form.
        $savedDefault = config('pangolin-sync.site_id');
        if ($savedDefault !== null && !isset($options[(string) $savedDefault])) {
            $options[(string) $savedDefault] = 'Site #' . $savedDefault;
        }

        foreach (NodeSiteResolver::parseMap(config('pangolin-sync.node_site_map')) as $mappedSiteId) {
            if (!isset($options[(string) $mappedSiteId])) {
                $options[(string) $mappedSiteId] = 'Site #' . $mappedSiteId;
            }
        }

        return $options;
    }

    private function resolveSitePlaceholder(Get $get): string
    {
        $fetched = $this->fetchSitesForForm($get);

        if ($fetched['options'] !== []) {
            return trans('pangolin-sync::strings.settings.site_id_placeholder');
        }

        return trans('pangolin-sync::strings.settings.site_id_placeholder_empty');
    }

    private function resolveSiteHelperText(Get $get): string
    {
        $fetched = $this->fetchSitesForForm($get);

        if ($fetched['error'] !== null) {
            return trans('pangolin-sync::strings.settings.site_id_load_error', [
                'error' => $fetched['error'],
            ]);
        }

        return trans('pangolin-sync::strings.settings.site_id_help');
    }

    /**
     * @return array{options: array<string, string>, error: string|null}
     */
    private function fetchLabelsForForm(Get $get): array
    {
        $apiUrl = $get('api_url');
        $apiKey = $get('api_key');
        $orgId = $get('org_id');

        return app(PangolinSyncService::class)->fetchLabelOptions(
            is_string($apiUrl) ? $apiUrl : null,
            is_string($apiKey) ? $apiKey : null,
            is_string($orgId) ? $orgId : null,
        );
    }

    /**
     * @return array<string, string>
     */
    private function resolveLabelOptions(Get $get): array
    {
        $fetched = $this->fetchLabelsForForm($get);
        $options = $fetched['options'];

        foreach (PangolinEndpoint::parseLabelIds(config('pangolin-sync.label_ids')) as $savedLabelId) {
            if (!isset($options[(string) $savedLabelId])) {
                $options[(string) $savedLabelId] = 'Label #' . $savedLabelId;
            }
        }

        return $options;
    }

    private function resolveLabelPlaceholder(Get $get): string
    {
        $fetched = $this->fetchLabelsForForm($get);

        if ($fetched['options'] !== []) {
            return trans('pangolin-sync::strings.settings.label_ids_placeholder');
        }

        return trans('pangolin-sync::strings.settings.label_ids_placeholder_empty');
    }

    private function resolveLabelHelperText(Get $get): string
    {
        $fetched = $this->fetchLabelsForForm($get);

        if ($fetched['error'] !== null) {
            return trans('pangolin-sync::strings.settings.label_ids_load_error', [
                'error' => $fetched['error'],
            ]);
        }

        return trans('pangolin-sync::strings.settings.label_ids_help');
    }

    /**
     * @return array<string, string>
     */
    private function pelicanNodeOptions(): array
    {
        $options = [];

        try {
            $nodes = DB::table('nodes')->orderBy('id')->get(['id', 'name']);

            foreach ($nodes as $node) {
                $id = (string) $node->id;
                $name = trim((string) ($node->name ?? ''));
                $options[$id] = $name !== '' ? sprintf('%s (#%s)', $name, $id) : 'Node #' . $id;
            }
        } catch (Throwable) {
            // Fall back to any stored node IDs below.
        }

        foreach (array_keys(NodeSiteResolver::parseMap(config('pangolin-sync.node_site_map'))) as $nodeId) {
            if (!isset($options[(string) $nodeId])) {
                $options[(string) $nodeId] = 'Node #' . $nodeId;
            }
        }

        return $options;
    }
}
