<?php

namespace App\Filament\Resources\Alerts\Schemas;

use App\Models\Alert;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AlertInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('title')->weight('bold')->columnSpanFull(),
                        TextEntry::make('message')->placeholder('-')->columnSpanFull(),
                        TextEntry::make('severity')->badge(),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('integration')->badge()->placeholder('-'),
                        TextEntry::make('key')->fontFamily('mono'),
                        TextEntry::make('occurrences'),
                        TextEntry::make('first_seen_at')->label('First seen')->dateTime(),
                        TextEntry::make('last_seen_at')->label('Last seen')->dateTime(),
                        TextEntry::make('notified_at')->label('Last notified')->dateTime()->placeholder('-'),
                        TextEntry::make('acknowledgedBy.name')->label('Acknowledged by')->placeholder('-'),
                        TextEntry::make('acknowledged_at')->label('Acknowledged')->dateTime()->placeholder('-'),
                        TextEntry::make('resolved_at')->label('Resolved')->dateTime()->placeholder('-'),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Details')
                    ->schema([
                        KeyValueEntry::make('context')
                            ->hiddenLabel()
                            ->state(fn (Alert $record): array => collect($record->context ?? [])
                                ->map(fn (mixed $value): string => is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value))
                                ->all()),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
