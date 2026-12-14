<?php

namespace App\Filament\Resources\MetaLeadForms\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class MetaLeadFormForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->description('Form names and questions come from Meta and change only when forms are synced.')
                    ->schema([
                        Select::make('loan_product_id')
                            ->label('Loan product')
                            ->relationship('product', 'name')
                            ->preload()
                            ->placeholder('Use the product answer in the form, if any')
                            ->helperText('Leads from this form are recorded under this product.'),
                        Toggle::make('is_active')
                            ->label('Ingest leads from this form')
                            ->default(true),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }
}
