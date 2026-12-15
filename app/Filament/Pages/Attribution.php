<?php

namespace App\Filament\Pages;

use App\Enums\AttributionDimension;
use App\Enums\AttributionModel;
use App\Enums\DataSource;
use App\Enums\Permission;
use App\Services\Audit\AuditLogger;
use App\Services\Reports\AttributionReport;
use App\Services\Reports\CsvExport;
use App\Services\Reports\DataFreshness;
use App\Services\Reports\ReportFilters;
use BackedEnum;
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
 * First-touch, last-touch and multi-touch attribution of leads and their
 * LMS outcomes to sources, channels, campaigns and landing pages.
 *
 * @property-read Schema $form
 */
class Attribution extends Page
{
    protected string $view = 'filament.pages.attribution';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsPointingIn;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 2;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ViewReports->value);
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
                    ->schema([
                        ...collect(Dashboard::filterFields())->map(fn ($field) => $field->live())->all(),
                        Select::make('model')
                            ->label('Attribution model')
                            ->options(AttributionModel::class)
                            ->default(AttributionModel::LastTouch->value)
                            ->selectablePlaceholder(false)
                            ->live(),
                        Select::make('dimension')
                            ->label('Group by')
                            ->options(AttributionDimension::class)
                            ->default(AttributionDimension::Source->value)
                            ->selectablePlaceholder(false)
                            ->live(),
                    ])
                    ->columns(6),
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
        $filters = ReportFilters::fromArray($this->filters);
        $report = app(AttributionReport::class);

        return [
            'provenance' => app(DataFreshness::class)->describe([DataSource::Leads, DataSource::LmsProgress]),
            'model' => $this->model(),
            'dimension' => $this->dimension(),
            'metrics' => AttributionReport::Metrics,
            'rows' => $report->rows($filters, $this->model(), $this->dimension()),
            'comparison' => $report->comparison($filters, $this->dimension()),
            'models' => AttributionModel::cases(),
            'range' => $filters->from->format('d M Y').' – '.$filters->until->format('d M Y'),
        ];
    }

    private function export(): StreamedResponse
    {
        abort_unless(Gate::allows(Permission::ExportReports->value), 403);

        $filters = ReportFilters::fromArray($this->filters);
        $model = $this->model();
        $dimension = $this->dimension();

        app(AuditLogger::class)->log(
            'report.exported',
            "Exported report \"attribution\" ({$model->getLabel()}, by {$dimension->getLabel()})",
            properties: ['report' => 'attribution', 'model' => $model->value, 'dimension' => $dimension->value, 'filters' => $filters->toArray()],
        );

        return app(CsvExport::class)->download(
            "fynnhub-attribution-{$model->value}-{$dimension->value}-{$filters->from->toDateString()}-to-{$filters->until->toDateString()}.csv",
            [$dimension->getLabel(), ...array_values(AttributionReport::Metrics)],
            app(AttributionReport::class)->rows($filters, $model, $dimension)->map(fn (array $row): array => array_values($row)),
        );
    }

    private function model(): AttributionModel
    {
        return AttributionModel::tryFrom((string) ($this->filters['model'] ?? '')) ?? AttributionModel::LastTouch;
    }

    private function dimension(): AttributionDimension
    {
        return AttributionDimension::tryFrom((string) ($this->filters['dimension'] ?? '')) ?? AttributionDimension::Source;
    }
}
