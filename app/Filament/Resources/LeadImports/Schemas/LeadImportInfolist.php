<?php

namespace App\Filament\Resources\LeadImports\Schemas;

use App\Models\LeadImport;
use App\Services\Imports\ImportFields;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Number;

class LeadImportInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Import')
                    ->schema([
                        TextEntry::make('file_name')->label('File'),
                        TextEntry::make('source.name')->label('Source'),
                        TextEntry::make('workspace.name')->label('Workspace')->placeholder('Source default'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('user.name')->label('Uploaded by')->placeholder('-'),
                        TextEntry::make('created_at')->label('Uploaded')->dateTime(),
                        TextEntry::make('file_size')->label('Size')->formatStateUsing(fn (int $state): string => Number::fileSize($state)),
                        TextEntry::make('completed_at')->label('Finished')->dateTime()->placeholder('-'),
                        TextEntry::make('error')->color('danger')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpan(2),
                Section::make('Results')
                    ->schema([
                        TextEntry::make('total_rows')->label('Rows in file')->numeric(),
                        TextEntry::make('created_rows')->label('New leads')->numeric(),
                        TextEntry::make('repeat_rows')->label('Added to existing leads')->numeric(),
                        TextEntry::make('already_imported_rows')->label('Already imported')->numeric(),
                        TextEntry::make('failed_rows')->label('Failed')->numeric()->color(fn (int $state): ?string => $state > 0 ? 'danger' : null),
                    ])
                    ->columns(2)
                    ->columnSpan(1),
                Section::make('Column mapping')
                    ->schema([
                        TextEntry::make('column_map')
                            ->hiddenLabel()
                            ->state(fn (LeadImport $record): array => collect((array) $record->column_map)
                                ->map(fn (string $header, string $field): string => ImportFields::label($field).' ← '.$header)
                                ->values()
                                ->all())
                            ->listWithLineBreaks()
                            ->bulleted()
                            ->placeholder('Not mapped yet'),
                        TextEntry::make('consent_wording')
                            ->label('Consent wording')
                            ->placeholder('No consent recorded with this import'),
                    ])
                    ->columns(2)
                    ->collapsible()
                    ->columnSpanFull(),
            ]);
    }
}
