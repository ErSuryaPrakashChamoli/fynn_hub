<?php

namespace App\Filament\Resources\Prospects\Pages;

use App\Enums\ProspectStage;
use App\Filament\Resources\Prospects\ProspectResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateProspect extends CreateRecord
{
    protected static string $resource = ProspectResource::class;

    /**
     * New prospects start at the beginning of the pipeline, owned by whoever
     * adds them unless someone else was chosen.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [
            ...$data,
            'stage' => ProspectStage::New,
            'stage_changed_at' => now(),
            'owner_user_id' => $data['owner_user_id'] ?? Auth::id(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
