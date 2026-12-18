<?php

namespace App\Filament\Resources\ApiClients\Schemas;

use App\Models\ApiClient;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ApiClientInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('kind')->badge(),
                        TextEntry::make('source.name')->label('Lead source')->placeholder('-'),
                        TextEntry::make('workspace.name')->label('Limited to')->placeholder('-'),
                        TextEntry::make('abilities')
                            ->state(fn (ApiClient $record): array => array_map(fn ($ability): string => $ability->value, $record->kind->abilities()))
                            ->badge()
                            ->color('gray'),
                        TextEntry::make('key_prefix')->label('Key starts with')->fontFamily('mono'),
                        IconEntry::make('require_signature')->label('Signature required')->boolean(),
                        TextEntry::make('allowed_ips')->label('Allowed IPs')->badge()->color('gray')->placeholder('Any'),
                        TextEntry::make('status')
                            ->state(fn (ApiClient $record): string => $record->isUsable() ? 'Active' : ($record->revoked_at !== null ? 'Revoked' : 'Disabled'))
                            ->badge()
                            ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'danger'),
                        TextEntry::make('last_used_at')->label('Last used')->dateTime()->placeholder('Never'),
                        TextEntry::make('last_used_ip')->label('Last IP')->placeholder('-'),
                        TextEntry::make('creator.name')->label('Issued by')->placeholder('-'),
                        TextEntry::make('created_at')->label('Issued')->dateTime(),
                        TextEntry::make('revoked_at')->label('Revoked')->dateTime()->placeholder('-'),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }
}
