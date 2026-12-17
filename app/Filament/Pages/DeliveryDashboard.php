<?php

namespace App\Filament\Pages;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\Deliverables\DeliverableResource;
use App\Filament\Support\Months;
use App\Services\Audit\AuditLogger;
use App\Services\Delivery\CapacityPlanner;
use App\Services\Delivery\DeliveryReport;
use App\Services\Platform\Entitlements;
use App\Services\Reports\CsvExport;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Promised against delivered, client by client, for a month; each team
 * member's outstanding, overdue and soon-due work; and their planned hours
 * against capacity for the next four weeks.
 *
 * @property-read Schema $form
 */
class DeliveryDashboard extends Page
{
    protected string $view = 'filament.pages.delivery-dashboard';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Delivery';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::ServiceDelivery) && Gate::allows(Permission::ViewDelivery->value);
    }

    public function mount(): void
    {
        $this->form->fill(['month' => now()->format('Y-m')]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('month')->options(fn (): array => Months::options(12, 1))->required()->selectablePlaceholder(false)->live(),
                    ])
                    ->columns(4),
            ])
            ->statePath('filters');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Export CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => Gate::allows(Permission::ExportReports->value))
                ->action(fn (): StreamedResponse => $this->export()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $report = app(DeliveryReport::class);
        $month = $this->month();
        $rows = $report->byClient($month);

        return [
            'month' => $month->format('F Y'),
            'monthKey' => $month->format('Y-m'),
            'rows' => $rows,
            'totals' => collect(['committed', 'planned', 'in_progress', 'awaiting_approval', 'delivered', 'overdue', 'remaining'])
                ->mapWithKeys(fn (string $key): array => [$key => $rows->sum($key)])
                ->all(),
            'workload' => $report->workload(),
            'capacity' => app(CapacityPlanner::class)->ahead(4),
            'deliverablesUrl' => DeliverableResource::getUrl('index'),
        ];
    }

    private function month(): CarbonImmutable
    {
        $value = $this->filters['month'] ?? null;

        return Months::parse(is_string($value) ? $value : null);
    }

    private function export(): StreamedResponse
    {
        abort_unless(Gate::allows(Permission::ExportReports->value), 403);

        $month = $this->month();

        app(AuditLogger::class)->log('report.exported', 'Exported report "delivery"', properties: ['report' => 'delivery', 'month' => $month->format('Y-m')]);

        return app(CsvExport::class)->download(
            'fynnhub-delivery-'.$month->format('Y-m').'.csv',
            ['Client', 'Committed', 'Planned', 'In progress', 'Awaiting approval', 'Delivered', 'Overdue', 'Remaining'],
            app(DeliveryReport::class)->byClient($month)->map(fn (array $row): array => array_slice(array_values($row), 1)),
        );
    }
}
