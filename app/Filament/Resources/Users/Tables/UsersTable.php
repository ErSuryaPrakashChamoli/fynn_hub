<?php

namespace App\Filament\Resources\Users\Tables;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable()->sortable(),
                TextColumn::make('role')->badge()->sortable(),
                IconColumn::make('is_active')->label('Active')->boolean(),
                IconColumn::make('multi_factor')
                    ->label('2FA')
                    ->state(fn (User $record): bool => $record->hasMultiFactorAuthentication())
                    ->boolean(),
                TextColumn::make('last_login_at')->label('Last sign-in')->since()->sortable()->placeholder('Never'),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('role')->options(UserRole::class),
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                self::resetMultiFactorAction(),
            ]);
    }

    /**
     * For a user who lost their authenticator and recovery codes: they set
     * up two-factor authentication again at their next sign-in.
     */
    public static function resetMultiFactorAction(): Action
    {
        return Action::make('resetMultiFactor')
            ->label('Reset 2FA')
            ->icon(Heroicon::OutlinedKey)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('The user will have to set up two-factor authentication again. Do this only after confirming their identity.')
            ->visible(fn (User $record): bool => $record->hasMultiFactorAuthentication()
                && $record->isNot(Auth::user())
                && Gate::allows('update', $record))
            ->action(function (User $record): void {
                $record->forceFill([
                    'app_authentication_secret' => null,
                    'app_authentication_recovery_codes' => null,
                ])->saveQuietly();

                app(AuditLogger::class)->log('user.mfa_reset', "Two-factor authentication reset for {$record->email}", $record);

                Notification::make()->title('Two-factor authentication reset')->success()->send();
            });
    }
}
