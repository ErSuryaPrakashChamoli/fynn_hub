<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Services\Audit\AuditLogger;
use App\Services\Leads\LeadQualityScorer;
use App\Services\Reports\CsvExport;
use App\Services\Reports\LeadQualityReport;
use App\Services\Reports\ReportFilters;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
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
        $filters = ReportFilters::fromArray($this->filters);
        $report = app(LeadQualityReport::class);

        return [
            'rates' => LeadQualityReport::Rates,
            'bySource' => $report->bySource($filters),
            'byBand' => $report->byScoreBand($filters),
            'factors' => LeadQualityScorer::Factors,
            'range' => $filters->from->format('d M Y').' – '.$filters->until->format('d M Y'),
        ];
    }

    private function export(): StreamedResponse
    {
        abort_unless(Gate::allows(Permission::ExportReports->value), 403);

        $filters = ReportFilters::fromArray($this->filters);
        $report = app(LeadQualityReport::class);

        app(AuditLogger::class)->log('report.exported', 'Exported report "lead quality"', properties: ['report' => 'lead_quality', 'filters' => $filters->toArray()]);

        $headers = ['Group', 'Leads', 'Average score'];

        foreach (LeadQualityReport::Rates as $label) {
            array_push($headers, $label, $label.' %');
        }

        $rows = $report->bySource($filters)->map(fn (array $row): array => ['Source: '.$row['group'], ...array_slice(array_values($row), 1)])
            ->concat($report->byScoreBand($filters)->map(fn (array $row): array => ['Score band: '.$row['group'], ...array_slice(array_values($row), 1)]));

        return app(CsvExport::class)->download(
            'fynnhub-lead-quality-'.$filters->from->toDateString().'-to-'.$filters->until->toDateString().'.csv',
            $headers,
            $rows,
        );
    }
}
