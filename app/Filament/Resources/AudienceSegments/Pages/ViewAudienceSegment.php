<?php

namespace App\Filament\Resources\AudienceSegments\Pages;

use App\Filament\Resources\AudienceSegments\AudienceSegmentResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewAudienceSegment extends ViewRecord
{
    protected static string $resource = AudienceSegmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
