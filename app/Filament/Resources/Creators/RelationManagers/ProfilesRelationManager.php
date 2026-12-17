<?php

namespace App\Filament\Resources\Creators\RelationManagers;

use App\Enums\CreatorPlatform;
use App\Filament\Support\DomainRules;
use App\Models\Creator;
use App\Models\CreatorProfile;
use App\Models\User;
use App\Services\Creators\CreatorProfiles;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

/**
 * The creator's profiles beyond the main one: another platform, or a
 * second account. A handle on a platform belongs to one creator.
 */
class ProfilesRelationManager extends RelationManager
{
    protected static string $relationship = 'profiles';

    protected static ?string $title = 'Other profiles';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('platform')
            ->columns([
                TextColumn::make('platform'),
                TextColumn::make('handle')->prefix('@')->url(fn (CreatorProfile $record): ?string => $record->profile_url, shouldOpenInNewTab: true),
                TextColumn::make('followers')->numeric()->placeholder('—'),
            ])
            ->headerActions([
                $this->profileAction('addProfile', 'Add profile', Heroicon::OutlinedPlus)
                    ->visible(fn (): bool => Gate::allows('create', CreatorProfile::class)),
            ])
            ->recordActions([
                $this->profileAction('editProfile', 'Edit', Heroicon::OutlinedPencilSquare)
                    ->visible(fn (CreatorProfile $record): bool => Gate::allows('update', $record))
                    ->fillForm(fn (CreatorProfile $record): array => $record->only(['platform', 'handle', 'profile_url', 'followers'])),
                DeleteAction::make()->modalDescription('Audience figures recorded for it are kept.'),
            ])
            ->emptyStateHeading('No other profiles')
            ->emptyStateDescription('Add the creator\'s accounts on other platforms, or a second account.');
    }

    private function profileAction(string $name, string $label, Heroicon $icon): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->schema([
                Select::make('platform')->options(CreatorPlatform::class)->required(),
                TextInput::make('handle')->required()->maxLength(100)->helperText('As on the platform, with or without "@".'),
                TextInput::make('profile_url')->label('Profile link')->url()->maxLength(500),
                TextInput::make('followers')->numeric()->integer()->minValue(0)->maxValue(10_000_000_000),
            ])
            ->action(function (array $data, ?CreatorProfile $record = null): void {
                $creator = $this->getOwnerRecord();
                assert($creator instanceof Creator);
                $user = Filament::auth()->user();
                assert($user instanceof User);

                $profile = DomainRules::attempt(fn (): CreatorProfile => $record === null
                    ? app(CreatorProfiles::class)->add($creator, $data, $user)
                    : app(CreatorProfiles::class)->update($record, $data, $user));

                Notification::make()->title("{$profile->platform->getLabel()} @{$profile->handle} saved")->success()->send();
            });
    }
}
