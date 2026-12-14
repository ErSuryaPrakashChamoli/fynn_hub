<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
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
                        TextEntry::make('role')->badge(),
                        IconEntry::make('is_active')->label('Active')->boolean(),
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
