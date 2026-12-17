<?php

namespace App\Filament\Resources\Users\Tables;

use App\Enums\UserRole;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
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
use Illuminate\Database\Eloquent\Builder;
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
                TextColumn::make('membership_role')
                    ->label('Role')
                    ->formatStateUsing(fn (?string $state, User $record): string => $state === UserRole::Custom->value
                        ? ($record->getAttribute('membership_custom_role') ?? UserRole::Custom->getLabel())
                        : (UserRole::tryFrom((string) $state)?->getLabel() ?? '-'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('membership_department')->label('Department')->placeholder('—')->toggleable(),
                IconColumn::make('membership_active')->label('Active')->boolean(),
                IconColumn::make('multi_factor')
                    ->label('2FA')
                    ->state(fn (User $record): bool => $record->hasMultiFactorAuthentication())
                    ->boolean(),
                TextColumn::make('last_login_at')->label('Last sign-in')->since()->sortable()->placeholder('Never'),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('role')
                    ->options(UserRole::class)
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null, fn (Builder $query, string $role): Builder => $query->whereHas('memberships', fn (Builder $membership) => $membership->where('organization_id', TenantContext::id())->where('role', $role)))),
                TernaryFilter::make('active')
                    ->label('Active')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereHas('memberships', fn (Builder $membership) => $membership->where('organization_id', TenantContext::id())->where('is_active', true)),
                        false: fn (Builder $query): Builder => $query->whereHas('memberships', fn (Builder $membership) => $membership->where('organization_id', TenantContext::id())->where('is_active', false)),
                    ),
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
                && ! UserForm::identityLocked($record)
                && Gate::allows('update', $record))
            ->action(function (User $record): void {
                abort_if(UserForm::identityLocked($record) || ! Gate::allows('update', $record), 403);

                $record->forceFill([
                    'app_authentication_secret' => null,
                    'app_authentication_recovery_codes' => null,
                ])->saveQuietly();

                app(AuditLogger::class)->log('user.mfa_reset', "Two-factor authentication reset for {$record->email}", $record);

                Notification::make()->title('Two-factor authentication reset')->success()->send();
            });
    }
}
