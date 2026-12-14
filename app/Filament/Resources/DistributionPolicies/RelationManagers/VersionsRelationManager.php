<?php

namespace App\Filament\Resources\DistributionPolicies\RelationManagers;

use App\Filament\Support\DomainRules;
use App\Models\DistributionPolicy;
use App\Models\DistributionPolicyVersion;
use App\Models\User;
use App\Services\Distribution\PolicyManager;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Every routing rule set the policy has had. Versions never change: each
 * decision points at the one it followed.
 */
class VersionsRelationManager extends RelationManager
{
    protected static string $relationship = 'versions';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('version')
            ->defaultSort('version', 'desc')
            ->columns([
                TextColumn::make('version')->prefix('v'),
                TextColumn::make('strategy')->badge(),
                TextColumn::make('fallback_strategy')->label('Fallback'),
                TextColumn::make('settings')
                    ->label('Settings')
                    ->state(fn (DistributionPolicyVersion $record): string => self::summary((array) $record->settings))
                    ->wrap(),
                TextColumn::make('conditions')
                    ->label('Conditions')
                    ->state(fn (DistributionPolicyVersion $record): string => self::summary((array) $record->conditions) ?: 'Every lead')
                    ->wrap(),
                TextColumn::make('author.name')->label('By')->placeholder('System'),
                TextColumn::make('created_at')->label('Saved')->dateTime(),
            ])
            ->recordActions([
                Action::make('restore')
                    ->label('Restore')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (DistributionPolicyVersion $record): bool => $record->version !== $this->getOwnerRecord()->current_version
                        && Gate::allows('update', $this->getOwnerRecord()))
                    ->requiresConfirmation()
                    ->modalDescription(fn (DistributionPolicyVersion $record): string => 'The rules of v'.$record->version.' become a new version. Earlier versions stay as they are.')
                    ->action(function (DistributionPolicyVersion $record): void {
                        /** @var DistributionPolicy $policy */
                        $policy = $this->getOwnerRecord();
                        Gate::authorize('update', $policy);

                        /** @var User $actor */
                        $actor = Auth::user();
                        DomainRules::attempt(fn (): DistributionPolicy => app(PolicyManager::class)->restore($policy, $record, $actor));

                        Notification::make()->title('Restored as v'.$policy->fresh()->current_version)->success()->send();
                    }),
            ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function summary(array $values): string
    {
        return collect($values)
            ->filter(fn (mixed $value): bool => $value !== null && $value !== [])
            ->map(fn (mixed $value, string $key): string => str_replace('_', ' ', $key).': '.(is_array($value) ? json_encode($value, JSON_UNESCAPED_SLASHES) : $value))
            ->implode('; ');
    }
}
