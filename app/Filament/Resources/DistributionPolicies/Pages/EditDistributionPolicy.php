<?php

namespace App\Filament\Resources\DistributionPolicies\Pages;

use App\Filament\Resources\DistributionPolicies\DistributionPolicyResource;
use App\Filament\Support\DomainRules;
use App\Models\DistributionPolicy;
use App\Models\User;
use App\Services\Distribution\PolicyManager;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditDistributionPolicy extends EditRecord
{
    protected static string $resource = DistributionPolicyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DistributionPolicyResource::simulateAction(),
            DistributionPolicyResource::replayAction(),
        ];
    }

    /**
     * Saved through PolicyManager: a change to the routing rules becomes a
     * new version; a rename or a priority change does not.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var DistributionPolicy $record */
        /** @var User $actor */
        $actor = Filament::auth()->user();

        return DomainRules::attempt(fn (): Model => app(PolicyManager::class)->save($record, $data, $actor));
    }

    protected function afterSave(): void
    {
        /** @var DistributionPolicy $policy */
        $policy = $this->record;

        DistributionPolicyResource::overlapWarning($policy)?->send();
    }
}
