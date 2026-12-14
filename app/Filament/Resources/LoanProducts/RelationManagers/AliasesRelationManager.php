<?php

namespace App\Filament\Resources\LoanProducts\RelationManagers;

use App\Models\ProductAlias;
use App\Services\Leads\ProductResolver;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Other names sources use for this product, for example "PL" or
 * "personal-loans". They are stored normalised.
 */
class AliasesRelationManager extends RelationManager
{
    protected static string $relationship = 'aliases';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('alias')
                    ->required()
                    ->maxLength(120)
                    ->dehydrateStateUsing(fn (string $state): string => ProductResolver::normalise($state))
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (ProductAlias::query()->where('alias', ProductResolver::normalise((string) $value))->exists()) {
                            $fail('This alias is already used by a product.');
                        }
                    })
                    ->helperText('Case, spaces and punctuation are ignored when matching.'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('alias')->fontFamily('mono')->searchable(),
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                DeleteAction::make(),
            ]);
    }
}
