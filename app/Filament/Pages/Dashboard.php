<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Support\Tenancy\TenantContext;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * The FynnHub dashboard. Its filters (date range, source, product) apply to
 * every lead widget; integration widgets always show the current state.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema(self::filterFields())
                    ->columns(4),
            ]);
    }

    /**
     * The date range, source, product and client filters, shared with the
     * Reports and Lead quality pages. The client filter shows only when the
     * member can see more than one client (or brand).
     *
     * @return list<DatePicker|Select>
     */
    public static function filterFields(): array
    {
        return [
            DatePicker::make('startDate')
                ->label('From')
                ->default(now()->subDays(29)->toDateString())
                ->maxDate(fn (Get $get) => $get('endDate') ?: now()),
            DatePicker::make('endDate')
                ->label('To')
                ->default(now()->toDateString())
                ->maxDate(now()),
            Select::make('sourceId')
                ->label('Source')
                ->placeholder('All sources')
                ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('productId')
                ->label('Loan product')
                ->placeholder('All products')
                ->options(fn (): array => LoanProduct::query()->orderBy('sort_order')->pluck('name', 'id')->all()),
            Select::make('workspaceId')
                ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                ->placeholder('All')
                ->options(fn (): array => ClientRequestResource::workspaceOptions())
                ->visible(fn (): bool => count(ClientRequestResource::workspaceOptions()) > 1),
        ];
    }

    /**
     * @return int|array<string, ?int>
     */
    public function getColumns(): int|array
    {
        return ['md' => 2, 'xl' => 4];
    }
}
