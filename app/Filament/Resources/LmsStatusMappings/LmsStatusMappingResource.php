<?php

namespace App\Filament\Resources\LmsStatusMappings;

use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Filament\Resources\LmsStatusMappings\Pages\ManageLmsStatusMappings;
use App\Models\LmsStatusMapping;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * How each FYNN-ON status value is labelled in FynnHub, and which milestone
 * or outcome it moves a lead to.
 */
class LmsStatusMappingResource extends Resource
{
    protected static ?string $model = LmsStatusMapping::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'LMS status mapping';

    protected static ?string $modelLabel = 'LMS status mapping';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('field')
                    ->label('LMS status field')
                    ->options(LmsStatusMapping::Fields)
                    ->required(),
                TextInput::make('lms_value')
                    ->label('LMS value')
                    ->required()
                    ->maxLength(60)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('field', $get('field'))),
                TextInput::make('label')->required()->maxLength(255),
                Select::make('milestone')->options(LmsMilestone::class)->placeholder('No milestone'),
                Select::make('outcome')->options(LmsOutcome::class)->placeholder('No outcome'),
                Toggle::make('is_active')->label('Active')->default(true),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('field')
                    ->formatStateUsing(fn (string $state): string => LmsStatusMapping::Fields[$state] ?? $state)
                    ->sortable(),
                TextColumn::make('lms_value')->label('LMS value')->fontFamily('mono')->searchable(),
                TextColumn::make('label')->searchable(),
                TextColumn::make('milestone')->badge()->placeholder('-'),
                TextColumn::make('outcome')->badge()->placeholder('-'),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('field')
            ->filters([
                SelectFilter::make('field')->options(LmsStatusMapping::Fields),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLmsStatusMappings::route('/'),
        ];
    }
}
