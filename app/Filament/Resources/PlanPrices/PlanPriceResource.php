<?php

namespace App\Filament\Resources\PlanPrices;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\PlanPrices\Pages\ManagePlanPrices;
use App\Models\PlanPrice;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * What each plan costs a month or a year, for platform administrators
 * only. A plan without a price is not sold online.
 */
class PlanPriceResource extends Resource
{
    /**
     * Ten million, so the credit for a larger plan is always exact.
     */
    private const int MaxAmount = 10_000_000;

    protected static ?string $model = PlanPrice::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 10;

    protected static bool $isGloballySearchable = false;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('plan')
                    ->options(fn (): array => collect(Plan::cases())->reject(fn (Plan $plan): bool => $plan === Plan::Trial)->mapWithKeys(fn (Plan $plan): array => [$plan->value => $plan->getLabel()])->all())
                    ->required()
                    ->disabledOn('edit'),
                Select::make('billing_interval')
                    ->label('Paid')
                    ->options(BillingInterval::class)
                    ->required()
                    ->disabledOn('edit')
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('plan', $get('plan')))
                    ->validationMessages(['unique' => 'This plan already has a price for that. Change it instead.']),
                TextInput::make('amount')
                    ->label('Price before tax')
                    ->numeric()
                    ->step(0.01)
                    ->minValue(1)
                    ->maxValue(self::MaxAmount)
                    ->required(),
                Select::make('currency')->options(InvoiceResource::Currencies)->default(fn (): string => (string) config('fynnhub.default_currency'))->required(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('amount')
            ->columns([
                TextColumn::make('plan'),
                TextColumn::make('billing_interval')->label('Paid'),
                TextColumn::make('amount')->label('Price before tax')->money(fn (PlanPrice $record): string => $record->currency)->sortable(),
                TextColumn::make('updated_at')->label('Changed')->since(),
            ])
            ->recordActions([
                EditAction::make()->modalDescription('The new price applies to payment pages opened from now on.'),
                DeleteAction::make()->modalDescription('The plan is no longer sold online for this interval. Periods already paid for stay as they are.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePlanPrices::route('/'),
        ];
    }
}
