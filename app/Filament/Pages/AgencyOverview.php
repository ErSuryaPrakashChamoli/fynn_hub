<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Support\Months;
use App\Services\Delivery\CapacityPlanner;
use App\Services\Finance\ClientStatement;
use App\Services\Platform\Entitlements;
use App\Services\Reports\AgencyOverviewReport;
use App\Services\Reports\DataFreshness;
use App\Services\Reports\UtilisationReport;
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
 * The agency at a glance: client retention over a year, what clients owe
 * and how late, leads waiting for an outcome by age, delivery health per
 * client, time agreed against time logged, and each department's month
 * and workload. Sections the plan or
 * the member's permissions do not cover are left out.
 *
 * @property-read Schema $form
 */
class AgencyOverview extends Page
{
    protected string $view = 'filament.pages.agency-overview';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = -1;

    protected static ?string $title = 'Agency overview';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    /**
     * For the agency's own team: client users, who see reports of their
     * own account, are kept out.
     */
    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ViewReports->value) && Gate::allows(Permission::ViewClients->value);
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
        $entitlements = app(Entitlements::class);
        $report = app(AgencyOverviewReport::class);
        $delivery = $entitlements->allows(Feature::ServiceDelivery);
        $finance = $entitlements->allows(Feature::Finance) && Gate::allows(Permission::ViewFinance->value);
        $workload = $delivery && Gate::allows(Permission::ViewDelivery->value);

        if ($finance) {
            $utilisation = app(UtilisationReport::class);
            $departments = $utilisation->byDepartment($utilisation->forMonth($month));
        }

        return [
            'month' => $month->format('F Y'),
            'retention' => $delivery ? $report->retention($month) : null,
            'receivables' => $finance ? $report->receivables() : null,
            'buckets' => ClientStatement::Buckets,
            'leadAges' => AgencyOverviewReport::LeadAges,
            'leads' => $report->leadAgeing(),
            'health' => $delivery ? $report->deliveryHealth($month) : null,
            'allocation' => $delivery && $finance ? $report->allocation($month) : null,
            'departments' => isset($departments) && $departments->contains(fn (array $row): bool => $row['department'] !== null) ? $departments : null,
            'workload' => $workload ? app(CapacityPlanner::class)->ahead(1)['departments']->keyBy(fn (array $row): string => (string) $row['department']) : collect(),
            'statementUrl' => fn (int $workspaceId, string $currency): string => ClientStatements::getUrl(['client' => $workspaceId, 'currency' => $currency]),
            'label' => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client',
            'provenance' => app(DataFreshness::class)->describe(array_values(array_filter([
                DataSource::Leads,
                DataSource::LmsProgress,
                $delivery ? DataSource::ServiceDelivery : null,
                $delivery ? DataSource::ClientRequests : null,
                $finance ? DataSource::Invoicing : null,
                $finance ? DataSource::Timesheets : null,
            ]))),
        ];
    }
}
