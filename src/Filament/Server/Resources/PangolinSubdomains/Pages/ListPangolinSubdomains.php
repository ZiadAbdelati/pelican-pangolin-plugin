<?php

namespace ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinSubdomains\Pages;

use Filament\Resources\Pages\ListRecords;
use ZiadAbdelati\PangolinSync\Filament\Server\Resources\PangolinSubdomains\PangolinSubdomainResource;

class ListPangolinSubdomains extends ListRecords
{
    protected static string $resource = PangolinSubdomainResource::class;

    public function getBreadcrumbs(): array
    {
        return [];
    }
}
