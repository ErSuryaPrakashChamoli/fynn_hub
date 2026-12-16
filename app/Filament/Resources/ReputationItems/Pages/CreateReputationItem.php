<?php

namespace App\Filament\Resources\ReputationItems\Pages;

use App\Filament\Resources\ReputationItems\ReputationItemResource;
use App\Filament\Support\DomainRules;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Services\Reputation\Reputation;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * A review or mention added by hand, through the same rules as imports.
 */
class CreateReputationItem extends CreateRecord
{
    protected static string $resource = ReputationItemResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);
        $source = ReputationSource::query()->findOrFail($data['reputation_source_id']);

        $item = DomainRules::attempt(fn (): ?ReputationItem => app(Reputation::class)->record($source, [
            ...$data,
            'published_at' => filled($data['published_at'] ?? null) ? CarbonImmutable::parse((string) $data['published_at'], (string) config('app.timezone'))->toIso8601String() : null,
        ], $user));

        if ($item === null) {
            throw ValidationException::withMessages(['data.body' => 'This review is already recorded for the source.']);
        }

        return $item;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
