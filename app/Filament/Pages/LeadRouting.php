<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\DecisionOutcome;
use App\Enums\Permission;
use App\Services\Reports\DataFreshness;
use App\Services\Reports\DistributionReport;
use App\Services\Reports\ReportFilters;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * How leads were routed in a period: decisions by strategy and outcome;
 * per employee the assignments and pool claims, time to confirmation,
 * capacity when leads were routed and the sales outcomes of the leads they
 * hold; and how pools fared. It shows the organization's own staff and how
 * they answer, so it is for members who see LMS deliveries, never client
 * users.
 *
 * @property-read Schema $form
 */
class LeadRouting extends Page
{
    protected string $view = 'filament.pages.lead-routing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Lead routing';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ViewDeliveries->value);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema(collect(Dashboard::filterFields())->take(2)->map(fn ($field) => $field->live())->all())
                    ->columns(['sm' => 2, 'lg' => 4])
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
        $filters = ReportFilters::fromArray($this->filters);
        $report = app(DistributionReport::class);

        return [
            'strategies' => $report->byStrategy($filters),
            'outcomes' => DecisionOutcome::cases(),
            'employees' => $report->byEmployee($filters),
            'capacity' => $report->capacity($filters),
            'sales' => $report->salesOutcomes($filters),
            'pools' => $report->pools($filters),
            'range' => $filters->from->format('d M Y').' – '.$filters->until->format('d M Y'),
            'provenance' => app(DataFreshness::class)->describe([DataSource::Distribution]),
        ];
    }
}
