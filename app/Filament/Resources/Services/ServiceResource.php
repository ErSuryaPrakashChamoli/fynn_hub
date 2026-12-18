<?php

namespace App\Filament\Resources\Services;

use App\Enums\DeliverableKind;
use App\Enums\Feature;
use App\Enums\ServiceCategory;
use App\Filament\Resources\Services\Pages\ManageServices;
use App\Models\Service;
use App\Services\Finance\BillingProfile;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * The services the organization sells, with suggested monthly
 * deliverables that pre-fill each client agreement.
 */
class ServiceResource extends Resource
{
    protected static ?string $model = Service::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?string $navigationLabel = 'Service catalogue';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::ServiceDelivery) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(150)->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('organization_id', TenantContext::id())),
                Select::make('category')->options(ServiceCategory::class)->required(),
                TextInput::make('default_monthly_fee')->label('Usual monthly fee')->prefix(BillingProfile::currentCurrency())->numeric()->minValue(0)->maxValue(999_999_999_999),
                Toggle::make('is_active')->label('Offered')->default(true)->inline(false),
                Textarea::make('description')->rows(2)->maxLength(2000)->columnSpanFull(),
                self::commitmentsRepeater('default_commitments')->label('Usual monthly deliverables'),
            ])
            ->columns(2);
    }

    /**
     * Monthly deliverables: a kind and a quantity per row.
     */
    public static function commitmentsRepeater(string $name): Repeater
    {
        return Repeater::make($name)
            ->schema([
                Select::make('kind')->options(DeliverableKind::class)->required()->searchable(),
                TextInput::make('quantity')->integer()->minValue(1)->maxValue(500)->required(),
            ])
            ->columns(2)
            ->defaultItems(0)
            ->maxItems(20)
            ->addActionLabel('Add deliverable')
            ->columnSpanFull();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('category')->badge()->color('gray'),
                TextColumn::make('default_monthly_fee')->label('Usual fee')->money(BillingProfile::currentCurrency())->placeholder('—'),
                TextColumn::make('default_commitments')
                    ->label('Usual deliverables')
                    ->state(fn (Service $record): string => collect($record->default_commitments ?? [])
                        ->map(fn (array $item): string => ($item['quantity'] ?? 0).' × '.(DeliverableKind::tryFrom((string) ($item['kind'] ?? ''))?->getLabel() ?? '?'))
                        ->implode(', '))
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('agreements_count')->counts('agreements')->label('Agreements'),
                IconColumn::make('is_active')->label('Offered')->boolean(),
            ])
            ->filters([
                SelectFilter::make('category')->options(ServiceCategory::class),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageServices::route('/'),
        ];
    }
}
