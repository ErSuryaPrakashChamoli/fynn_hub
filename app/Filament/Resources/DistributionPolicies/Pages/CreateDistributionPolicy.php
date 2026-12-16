<?php

namespace App\Filament\Resources\DistributionPolicies\Pages;

use App\Filament\Resources\DistributionPolicies\DistributionPolicyResource;
use App\Filament\Support\DomainRules;
use App\Models\DistributionPolicy;
use App\Models\User;
use App\Services\Distribution\PolicyManager;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateDistributionPolicy extends CreateRecord
{
    protected static string $resource = DistributionPolicyResource::class;

    /**
     * Saved through PolicyManager, which validates the rules and records
     * version 1.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $actor */
        $actor = Filament::auth()->user();

        return DomainRules::attempt(fn (): Model => app(PolicyManager::class)->save(null, $data, $actor));
    }

    protected function afterCreate(): void
    {
        /** @var DistributionPolicy $policy */
        $policy = $this->record;

        DistributionPolicyResource::overlapWarning($policy)?->send();
    }
}
