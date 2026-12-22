<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Permission;
use App\Enums\ReportFormat;
use App\Enums\ReportType;
use App\Services\Audit\AuditLogger;
use App\Services\Reports\DataFreshness;
use App\Services\Reports\LeadReport;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportTables;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use UnitEnum;

/**
 * Lead volume, LMS conversion and delivery performance, with Excel and CSV
 * exports and a print layout (for PDF).
 *
 * @property-read Schema $form
 */
class Reports extends Page
{
    protected string $view = 'filament.pages.reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 1;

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
                ->label('Export CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => Gate::allows(Permission::ExportReports->value))
                ->modalDescription('Exports use the filters on this page. Every export is recorded in the audit log.')
                ->schema([
                    Radio::make('report')
                        ->options(collect([ReportType::BySource, ReportType::ByProduct, ReportType::Deliveries, ReportType::LeadQuality, ReportType::Leads])
                            ->mapWithKeys(fn (ReportType $type): array => [$type->value => $type->getLabel()])
                            ->all())
                        ->default(ReportType::BySource->value)
                        ->required()
                        ->live(),
                    Radio::make('format')
                        ->options(ReportFormat::class)
                        ->default(ReportFormat::Excel)
                        ->required()
                        ->inline(),
                    Toggle::make('include_contact')
                        ->label('Include full mobile numbers and emails')
                        ->helperText('Otherwise they are masked. Handle the file as confidential customer data.')
                        ->visible(fn (Get $get): bool => $get('report') === ReportType::Leads->value && Gate::allows(Permission::RevealContactDetails->value)),
                ])
                ->modalSubmitActionLabel('Download')
                ->action(fn (array $data): Response => $this->export(
                    ReportType::from((string) $data['report']),
                    $data['format'] instanceof ReportFormat ? $data['format'] : ReportFormat::from((string) $data['format']),
                    (bool) ($data['include_contact'] ?? false),
                )),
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
        $filters = $this->reportFilters();
        $report = app(LeadReport::class);

        return [
            'columns' => LeadReport::Columns,
            'totals' => $report->totals($filters),
            'disbursedAmount' => $report->disbursedAmount($filters),
            'bySource' => $report->bySource($filters),
            'byProduct' => $report->byProduct($filters),
            'deliveries' => $report->deliveryPerformance($filters),
            'range' => $filters->from->format('d M Y').' – '.$filters->until->format('d M Y'),
            'provenance' => app(DataFreshness::class)->describe([DataSource::Leads, DataSource::LmsDeliveries, DataSource::LmsProgress]),
        ];
    }

    public function reportFilters(): ReportFilters
    {
        return ReportFilters::fromArray($this->filters);
    }

    private function export(ReportType $type, ReportFormat $format, bool $includeContact): Response
    {
        abort_unless(Gate::allows(Permission::ExportReports->value), 403);

        $includeContact = $includeContact && $type === ReportType::Leads && Gate::allows(Permission::RevealContactDetails->value);
        $filters = $this->reportFilters();

        app(AuditLogger::class)->log(
            'report.exported',
            "Exported report \"{$type->value}\" as {$format->getLabel()}".($includeContact ? ' with full contact details' : ''),
            properties: ['report' => $type->value, 'format' => $format->value, 'filters' => $filters->toArray(), 'include_contact' => $includeContact],
        );

        return app(ReportTables::class)->download($type, $filters, $format, $includeContact);
    }
}
