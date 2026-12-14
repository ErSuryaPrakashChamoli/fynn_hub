<?php

namespace App\Filament\Resources\LoanProducts\Schemas;

use App\Models\LoanProduct;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class LoanProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextInput::make('name')->required()->maxLength(255),
                        TextInput::make('code')
                            ->required()
                            ->regex('/^[a-z0-9_]+$/')
                            ->maxLength(60)
                            ->unique(ignoreRecord: true)
                            ->disabledOn('edit')
                            ->helperText('Lowercase letters, digits and underscores. Cannot be changed later.'),
                        Select::make('lms_code')
                            ->label('LMS product')
                            ->options(array_combine(LoanProduct::LmsCodes, array_map(fn (string $code): string => str($code)->headline()->toString(), LoanProduct::LmsCodes)))
                            ->placeholder('Not sent to the LMS as a product')
                            ->helperText('The FYNN-ON product this maps to. Products the LMS does not have are sent as "Other".'),
                        TextInput::make('sort_order')->numeric()->minValue(0)->default(0),
                        Toggle::make('is_active')->label('Active')->default(true),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }
}
