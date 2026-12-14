<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Models\Lead;
use App\Services\Audit\AuditLogger;
use App\Services\Distribution\DistributionPolicy;
use App\Services\Reports\CsvExport;
use App\Services\Reports\LeadReport;
use App\Services\Reports\ReportFilters;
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
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Lead volume, LMS conversion and delivery performance, with CSV exports.
 *
 * @property-read Schema $form
 */
class Reports extends Page
{
    /**
     * @var list<string>
     */
    private const array LeadExportHeaders = [
        'Reference', 'Central lead ID', 'Received', 'Source', 'Channel', 'Loan product', 'Customer name', 'Mobile', 'Email',
        'City', 'State', 'Pincode', 'Requested amount', 'Distribution status', 'Distribution reason', 'LMS record',
        'LMS milestone', 'LMS outcome', 'LMS status', 'Assigned to', 'Approved amount', 'Disbursed amount',
        'Website lead ID', 'Meta lead ID', 'UTM source', 'UTM campaign',
    ];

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
                ->modalDescription('Exports use the filters on this page. Every export is recorded in the audit log.')
                ->schema([
                    Radio::make('report')
                        ->options([
                            'by_source' => 'Summary by source',
                            'by_product' => 'Summary by loan product',
                            'deliveries' => 'Delivery performance',
                            'leads' => 'Lead list',
                        ])
                        ->default('by_source')
                        ->required()
                        ->live(),
                    Toggle::make('include_contact')
                        ->label('Include full mobile numbers and emails')
                        ->helperText('Otherwise they are masked. Handle the file as confidential customer data.')
                        ->visible(fn (Get $get): bool => $get('report') === 'leads' && Gate::allows(Permission::RevealContactDetails->value)),
                ])
                ->modalSubmitActionLabel('Download')
                ->action(fn (array $data): StreamedResponse => $this->export($data['report'], (bool) ($data['include_contact'] ?? false))),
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
        ];
    }

    public function reportFilters(): ReportFilters
    {
        return ReportFilters::fromArray($this->filters);
    }

    private function export(string $type, bool $includeContact): StreamedResponse
    {
        abort_unless(Gate::allows(Permission::ExportReports->value), 403);

        $includeContact = $includeContact && $type === 'leads' && Gate::allows(Permission::RevealContactDetails->value);
        $filters = $this->reportFilters();
        $report = app(LeadReport::class);
        $csv = app(CsvExport::class);
        $filename = 'fynnhub-'.str_replace('_', '-', $type).'-'.$filters->from->toDateString().'-to-'.$filters->until->toDateString().'.csv';

        app(AuditLogger::class)->log(
            'report.exported',
            "Exported report \"{$type}\"".($includeContact ? ' with full contact details' : ''),
            properties: ['report' => $type, 'filters' => $filters->toArray(), 'include_contact' => $includeContact],
        );

        return match ($type) {
            'by_source', 'by_product' => $csv->download(
                $filename,
                [$type === 'by_source' ? 'Source' : 'Loan product', ...array_values(LeadReport::Columns)],
                ($type === 'by_source' ? $report->bySource($filters) : $report->byProduct($filters))
                    ->map(fn (array $row): array => [$row['name'], ...array_map(fn (string $column): int => (int) $row[$column], array_keys(LeadReport::Columns))]),
            ),
            'deliveries' => $csv->download(
                $filename,
                ['Target', 'Queued', 'Delivered', 'Waiting', 'Rejected', 'Failed', 'Average attempts', 'Success rate %'],
                $report->deliveryPerformance($filters)->map(fn (array $row): array => array_values($row)),
            ),
            default => $csv->download($filename, self::LeadExportHeaders, $this->leadRows($filters, $includeContact)),
        };
    }

    /**
     * @return iterable<list<mixed>>
     */
    private function leadRows(ReportFilters $filters, bool $includeContact): iterable
    {
        $leads = app(LeadReport::class)->leads($filters)
            ->with(['source', 'product', 'contact', 'lmsState', 'firstAttribution'])
            ->orderBy('received_at')
            ->lazy(500);

        foreach ($leads as $lead) {
            /** @var Lead $lead */
            yield [
                $lead->reference,
                $lead->central_lead_id,
                $lead->received_at->toDateTimeString(),
                $lead->source?->name,
                $lead->channel->getLabel(),
                $lead->product?->name ?? $lead->product_name,
                $lead->customer_name,
                $includeContact ? $lead->contact?->mobile : $lead->contact?->maskedMobile(),
                $includeContact ? $lead->contact?->email : $lead->contact?->maskedEmail(),
                $lead->city,
                $lead->state,
                $lead->pincode,
                $lead->requested_amount,
                $lead->distribution_status->getLabel(),
                DistributionPolicy::reasonLabel($lead->distribution_reason),
                $lead->lms_record_id === null ? null : $lead->lms_record_type.' #'.$lead->lms_record_id,
                $lead->lms_milestone?->getLabel(),
                $lead->lms_outcome?->getLabel(),
                $lead->lms_status_label,
                $lead->lmsState?->assignee_name,
                $lead->lmsState?->approved_amount,
                $lead->lmsState?->disbursed_amount,
                $lead->website_lead_id,
                $lead->meta_lead_id,
                $lead->firstAttribution?->utm_source,
                $lead->firstAttribution?->utm_campaign,
            ];
        }
    }
}
