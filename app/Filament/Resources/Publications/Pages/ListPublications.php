<?php

namespace App\Filament\Resources\Publications\Pages;

use App\Filament\Resources\Publications\PublicationResource;
use Filament\Resources\Pages\ListRecords;

class ListPublications extends ListRecords
{
    protected static string $resource = PublicationResource::class;

    public function getSubheading(): ?string
    {
        return 'Schedule posts from approved content. Times are in '.PublicationResource::timezone().'.';
    }
}
