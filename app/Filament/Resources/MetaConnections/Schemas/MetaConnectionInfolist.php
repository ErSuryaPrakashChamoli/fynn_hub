<?php

namespace App\Filament\Resources\MetaConnections\Schemas;

use App\Models\MetaConnection;
use App\Services\Meta\MetaConnectionManager;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class MetaConnectionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('business_id')->label('Business ID')->placeholder('-'),
                        TextEntry::make('token_type')->label('Token type'),
                        IconEntry::make('is_active')->label('Active')->boolean(),
                        TextEntry::make('status')->label('Token status')->badge(),
                        TextEntry::make('token_expires_at')->label('Token expires')->dateTime()->placeholder('Never'),
                        TextEntry::make('data_access_expires_at')->label('Data access expires')->dateTime()->placeholder('-'),
                        TextEntry::make('last_checked_at')->label('Last checked')->since()->placeholder('Never'),
                        TextEntry::make('scopes')->label('Granted permissions')->badge()->color('gray')->placeholder('Not checked')->columnSpan(2),
                        TextEntry::make('missing_scopes')
                            ->label('Missing permissions')
                            ->state(fn (MetaConnection $record): array => $record->scopes === null ? [] : array_values(array_diff(MetaConnectionManager::RequiredScopes, $record->scopes)))
                            ->badge()
                            ->color('danger')
                            ->placeholder('None')
                            ->columnSpan(2),
                        TextEntry::make('last_error')->label('Last error')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }
}
