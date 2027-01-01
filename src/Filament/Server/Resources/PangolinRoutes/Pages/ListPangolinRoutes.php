<?php

namespace ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinRoutes\Pages;

use Filament\Resources\Pages\ListRecords;
use ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinRoutes\PangolinRouteResource;

class ListPangolinRoutes extends ListRecords
{
    protected static string $resource = PangolinRouteResource::class;

    public function getBreadcrumbs(): array
    {
        return [];
    }
}
