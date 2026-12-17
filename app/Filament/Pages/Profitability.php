<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Support\Months;
use App\Services\Platform\Entitlements;
use App\Services\Reports\DataFreshness;
use App\Services\Reports\ProfitabilityReport;
use App\Services\Reports\WorkProfitabilityReport;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What each client and each service earned and cost in a month, and what
 * each project has earned and cost so far: revenue invoiced, the cost of
 * the team's time and expenses, and the margin left.
 *
 * @property-read Schema $form
 */
class Profitability extends Page
{
    protected string $view = 'filament.pages.profitability';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 4;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Finance) && Gate::allows(Permission::ViewFinance->value);
    }

    public function mount(): void
    {
        $this->form->fill(['month' => CarbonImmutable::now(TenantContext::timezone())->format('Y-m')]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('month')->options(fn (): array => Months::options(12, 0, TenantContext::timezone()))->required()->selectablePlaceholder(false)->live(),
                    ])
                    ->columns(4)
                    ->extraAttributes(['class' => 'fi-report-filters']),
            ])
            ->statePath('filters');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label('Print or save as PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->alpineClickHandler('window.print()'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $month = Months::parse(is_string($this->filters['month'] ?? null) ? $this->filters['month'] : null, TenantContext::timezone());

        return [
            'report' => app(ProfitabilityReport::class)->forMonth($month),
            'services' => app(WorkProfitabilityReport::class)->byService($month),
            'projects' => app(WorkProfitabilityReport::class)->byProject(),
            'month' => $month->format('F Y'),
            'label' => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client',
            'provenance' => app(DataFreshness::class)->describe([DataSource::Invoicing, DataSource::Timesheets, DataSource::Expenses]),
        ];
    }
}
