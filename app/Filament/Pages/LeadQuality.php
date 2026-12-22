<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Permission;
use App\Enums\ReportFormat;
use App\Enums\ReportType;
use App\Services\Audit\AuditLogger;
use App\Services\Leads\LeadQualityScorer;
use App\Services\Reports\DataFreshness;
use App\Services\Reports\LeadQualityReport;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportTables;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use UnitEnum;

/**
 * Which sources bring leads that the LMS qualifies, approves and disburses,
 * and whether the intake quality score predicts it.
 *
 * @property-read Schema $form
 */
class LeadQuality extends Page
{
    protected string $view = 'filament.pages.lead-quality';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Lead quality';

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
                    ->schema(collect(Dashboard::filterFields())->map(fn ($field) => $field->live())->all())
                    ->columns(['sm' => 2, 'lg' => 4]),
            ])
            ->statePath('filters');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Export')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => Gate::allows(Permission::ExportReports->value))
                ->schema([
                    Radio::make('format')
                        ->options(ReportFormat::class)
                        ->default(ReportFormat::Excel)
                        ->required()
                        ->inline(),
                ])
                ->modalSubmitActionLabel('Download')
                ->action(fn (array $data): Response => $this->export($data['format'] instanceof ReportFormat ? $data['format'] : ReportFormat::from((string) $data['format']))),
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
        $report = app(LeadQualityReport::class);

        return [
            'rates' => LeadQualityReport::Rates,
            'bySource' => $report->bySource($filters),
            'byBand' => $report->byScoreBand($filters),
            'factors' => LeadQualityScorer::Factors,
            'range' => $filters->from->format('d M Y').' – '.$filters->until->format('d M Y'),
            'provenance' => app(DataFreshness::class)->describe([DataSource::Leads, DataSource::LmsProgress]),
        ];
    }

    private function export(ReportFormat $format): Response
    {
        abort_unless(Gate::allows(Permission::ExportReports->value), 403);

        $filters = ReportFilters::fromArray($this->filters);

        app(AuditLogger::class)->log('report.exported', "Exported report \"lead quality\" as {$format->getLabel()}", properties: ['report' => ReportType::LeadQuality->value, 'format' => $format->value, 'filters' => $filters->toArray()]);

        return app(ReportTables::class)->download(ReportType::LeadQuality, $filters, $format);
    }
}
