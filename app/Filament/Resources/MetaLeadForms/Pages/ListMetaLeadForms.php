<?php

namespace App\Filament\Resources\MetaLeadForms\Pages;

use App\Filament\Resources\MetaLeadForms\MetaLeadFormResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Forms are synced from Meta (Meta connections → Page → Sync forms).
 */
class ListMetaLeadForms extends ListRecords
{
    protected static string $resource = MetaLeadFormResource::class;
}
