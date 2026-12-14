<?php

namespace App\Filament\Resources\MetaLeadForms\Schemas;

use App\Models\MetaLeadForm;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class MetaLeadFormInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('form_id')->label('Form ID')->fontFamily('mono')->copyable(),
                        TextEntry::make('page.name')->label('Page'),
                        TextEntry::make('status')->badge()->color('gray')->placeholder('-'),
                        TextEntry::make('product.name')->label('Loan product')->placeholder('From form answers'),
                        IconEntry::make('is_active')->label('Ingesting')->boolean(),
                        TextEntry::make('last_synced_at')->label('Synced')->since()->placeholder('Never'),
                        TextEntry::make('last_lead_at')->label('Last lead')->since()->placeholder('Never'),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Questions')
                    ->description('Map custom questions under Configuration → Lead sources → Facebook / Instagram → Field mappings.')
                    ->schema([
                        KeyValueEntry::make('questions')
                            ->hiddenLabel()
                            ->keyLabel('Key')
                            ->valueLabel('Question')
                            ->state(fn (MetaLeadForm $record): array => collect($record->questions ?? [])
                                ->filter(fn (mixed $question): bool => is_array($question) && isset($question['key']))
                                ->mapWithKeys(fn (array $question): array => [(string) $question['key'] => (string) ($question['label'] ?? $question['type'] ?? '')])
                                ->all()),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
