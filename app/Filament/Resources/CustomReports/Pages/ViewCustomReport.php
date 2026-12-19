<?php

namespace App\Filament\Resources\CustomReports\Pages;

use App\Enums\AnalysisKind;
use App\Enums\Permission;
use App\Enums\ReportDimension;
use App\Enums\ReportFormat;
use App\Enums\ReportMetric;
use App\Enums\ReportType;
use App\Filament\Resources\CustomReports\CustomReportResource;
use App\Filament\Support\AnalysisAction;
use App\Models\CustomReport;
use App\Services\Analysis\AnalysisFigures;
use App\Services\Analysis\AnalysisSources;
use App\Services\Audit\AuditLogger;
use App\Services\Reports\CustomReportBuilder;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportTables;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\Response;

/**
 * A custom report run over whole days (the last 30 unless others are
 * chosen; the dates stay in the address), with an export of every row
 * and a print layout.
 *
 * @property CustomReport $record
 */
class ViewCustomReport extends ViewRecord
{
    protected static string $resource = CustomReportResource::class;

    #[Url]
    public ?string $startDate = null;

    #[Url]
    public ?string $endDate = null;

    /**
     * @var array{columns: list<string>, rows: list<list<string|int|float|null>>, totals: list<string|int|float|null>}|null
     */
    private ?array $result = null;

    private ?string $currency = null;

    public function reportFilters(): ReportFilters
    {
        return $this->record->reportFilters($this->startDate, $this->endDate);
    }

    /**
     * The report for its dates, worked out once per request.
     *
     * @return array{columns: list<string>, rows: list<list<string|int|float|null>>, totals: list<string|int|float|null>}
     */
    public function result(): array
    {
        return $this->result ??= app(CustomReportBuilder::class)->run($this->record, $this->reportFilters());
    }

    public function rangeLabel(): string
    {
        $filters = $this->reportFilters();

        return $filters->from->format('d M Y').($filters->from->isSameDay($filters->until) ? '' : ' – '.$filters->until->format('d M Y'));
    }

    /**
     * A metric as shown on screen, amounts in the organization's currency.
     */
    public function display(ReportMetric $metric, int|float|null $value): string
    {
        return $metric->format($value, $this->currency ??= TenantContext::currency());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('dates')
                ->label('Dates')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->fillForm(fn (): array => ['startDate' => $this->reportFilters()->from->toDateString(), 'endDate' => $this->reportFilters()->until->toDateString()])
                ->schema([
                    DatePicker::make('startDate')->label('From')->required()->maxDate(now()),
                    DatePicker::make('endDate')->label('To')->required()->maxDate(now()),
                ])
                ->modalSubmitActionLabel('Show')
                ->action(function (array $data): void {
                    $this->startDate = (string) $data['startDate'];
                    $this->endDate = (string) $data['endDate'];
                }),
            AnalysisAction::make(
                AnalysisKind::Leads,
                fn (): AnalysisFigures => app(AnalysisSources::class)->leads($this->record, $this->reportFilters(), CustomReportResource::describeFilters($this->record)),
                'the report\'s name, its dates, the leads it is narrowed to, and its rows and totals as shown below',
            )->hidden(fn (): bool => in_array(ReportDimension::Employee, $this->record->dimensionList(), true)),
            Action::make('export')
                ->label('Export')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => Gate::allows(Permission::ExportReports->value))
                ->modalDescription('Every row of the report for its dates, then the totals. Every export is recorded in the audit log.')
                ->schema([
                    Radio::make('format')->options(ReportFormat::class)->default(ReportFormat::Excel)->required()->inline(),
                ])
                ->modalSubmitActionLabel('Download')
                ->action(fn (array $data): Response => $this->export($data['format'] instanceof ReportFormat ? $data['format'] : ReportFormat::from((string) $data['format']))),
            Action::make('print')
                ->label('Print or save as PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->alpineClickHandler('window.print()'),
            EditAction::make(),
        ];
    }

    private function export(ReportFormat $format): Response
    {
        abort_unless(Gate::allows(Permission::ExportReports->value), 403);

        $filters = $this->reportFilters();

        app(AuditLogger::class)->log(
            'report.exported',
            "Exported custom report \"{$this->record->name}\" as {$format->getLabel()}",
            $this->record,
            ['report' => ReportType::Custom->value, 'custom_report_id' => $this->record->getKey(), 'format' => $format->value, 'filters' => $filters->toArray()],
        );

        return app(ReportTables::class)->download(ReportType::Custom, $filters, $format, custom: $this->record);
    }
}
