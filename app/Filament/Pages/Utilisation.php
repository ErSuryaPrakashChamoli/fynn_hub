<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Support\Months;
use App\Services\Platform\Entitlements;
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
 * How each member's month went against their capacity: time logged, on
 * clients, billable, and the share of capacity that was billable work;
 * then the same per department once the organization has departments.
 *
 * @property-read Schema $form
 */
class Utilisation extends Page
{
    protected string $view = 'filament.pages.utilisation';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartPie;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 5;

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

        $report = app(UtilisationReport::class);
        $rows = $report->forMonth($month);

        return [
            'rows' => $rows,
            'departments' => $report->byDepartment($rows),
            'month' => $month->format('F Y'),
            'provenance' => app(DataFreshness::class)->describe([DataSource::Timesheets]),
        ];
    }
}
