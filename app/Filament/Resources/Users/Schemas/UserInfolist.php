<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class UserInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('email'),
                        TextEntry::make('role')
                            ->state(fn (User $record): ?UserRole => $record->memberships()->where('organization_id', TenantContext::id())->first()?->role)
                            ->badge(),
                        IconEntry::make('membership_active')
                            ->label('Active member')
                            ->state(fn (User $record): bool => (bool) $record->memberships()->where('organization_id', TenantContext::id())->value('is_active'))
                            ->boolean(),
                        TextEntry::make('multi_factor')
                            ->label('Two-factor authentication')
                            ->state(fn (User $record): string => $record->hasMultiFactorAuthentication() ? 'Enabled' : 'Not set up')
                            ->badge()
                            ->color(fn (string $state): string => $state === 'Enabled' ? 'success' : 'warning'),
                        TextEntry::make('last_login_at')->label('Last sign-in')->dateTime()->placeholder('Never'),
                        TextEntry::make('last_login_ip')->label('Last sign-in IP')->placeholder('-'),
                        TextEntry::make('created_at')->dateTime(),
                    ])
                    ->columns(4),
            ]);
    }
}
