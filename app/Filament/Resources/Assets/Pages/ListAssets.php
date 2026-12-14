<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\Resources\Assets\AssetResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAssets extends ListRecords
{
    protected static string $resource = AssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Upload asset'),
        ];
    }

    public function getSubheading(): ?string
    {
        if (config('fynnhub.assets.scanner') !== 'none') {
            return null;
        }

        return config('fynnhub.assets.allow_unscanned')
            ? 'Malware scanning is not configured: uploaded files are used without a scan.'
            : 'Malware scanning is not configured: uploaded files stay quarantined until it is.';
    }
}
