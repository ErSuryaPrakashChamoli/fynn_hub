<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Models\Brand;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The client's brands and their guidelines. Guideline files are documents
 * linked to the brand.
 */
class BrandsRelationManager extends RelationManager
{
    protected static string $relationship = 'brands';

    protected static ?string $title = 'Brands';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(150),
                TextInput::make('tagline')->maxLength(255),
                Textarea::make('description')->rows(2)->maxLength(2000)->columnSpanFull(),
                Textarea::make('tone_of_voice')->label('Tone of voice')->rows(2)->maxLength(2000)->columnSpanFull(),
                Repeater::make('colors')
                    ->schema([
                        TextInput::make('name')->required()->maxLength(50),
                        ColorPicker::make('hex')->label('Colour')->required()->regex('/^#[0-9a-fA-F]{6}$/'),
                    ])
                    ->columns(2)
                    ->maxItems(12)
                    ->defaultItems(0)
                    ->addActionLabel('Add colour')
                    ->columnSpanFull(),
                TagsInput::make('fonts')->placeholder('Add a font')->columnSpanFull(),
                Textarea::make('guidelines')->label('Rules (do\'s and don\'ts)')->rows(4)->maxLength(5000)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('tagline')->placeholder('—')->limit(40),
                ColorColumn::make('palette')
                    ->label('Colours')
                    ->state(fn (Brand $record): array => array_column($record->colors ?? [], 'hex')),
                TextColumn::make('fonts')->badge()->placeholder('—'),
                TextColumn::make('documents_count')->counts('documents')->label('Files'),
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
