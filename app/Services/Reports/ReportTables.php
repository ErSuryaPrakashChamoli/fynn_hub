<?php

namespace App\Services\Reports;

use App\Enums\ReportFormat;
use App\Enums\ReportType;
use App\Models\CustomReport;
use App\Models\Lead;
use App\Services\Distribution\EligibilityPolicy;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A report as a table (headers and rows), the same for a download and a
 * scheduled email, written as Excel or CSV.
 */
class ReportTables
{
    /**
     * Leads read per page when exporting.
     */
    private const int PageSize = 500;

    /**
     * @var list<string>
     */
    public const array LeadHeaders = [
        'Reference', 'Central lead ID', 'Received', 'Source', 'Channel', 'Loan product', 'Customer name', 'Mobile', 'Email',
        'City', 'State', 'Pincode', 'Requested amount', 'Distribution status', 'Distribution reason', 'LMS record',
        'LMS milestone', 'LMS outcome', 'LMS status', 'Assigned to', 'Approved amount', 'Disbursed amount',
        'Website lead ID', 'Meta lead ID', 'UTM source', 'UTM campaign',
    ];

    public function __construct(
        private LeadReport $leads,
        private LeadQualityReport $quality,
        private CsvExport $csv,
        private SpreadsheetExport $spreadsheet,
        private CustomReportBuilder $custom,
    ) {}

    /**
     * The table of a report type; a custom report's when the type is Custom.
     *
     * @return array{0: list<string>, 1: iterable<list<mixed>>}
     */
    public function table(ReportType $type, ReportFilters $filters, bool $includeContact = false, ?CustomReport $custom = null): array
    {
        return match ($type) {
            ReportType::BySource, ReportType::ByProduct => [
                [$type === ReportType::BySource ? 'Source' : 'Loan product', ...array_values(LeadReport::Columns)],
                ($type === ReportType::BySource ? $this->leads->bySource($filters) : $this->leads->byProduct($filters))
                    ->map(fn (array $row): array => [$row['name'], ...array_map(fn (string $column): int => (int) $row[$column], array_keys(LeadReport::Columns))])
                    ->all(),
            ],
            ReportType::Deliveries => [
                ['Target', 'Queued', 'Delivered', 'Waiting', 'Rejected', 'Failed', 'Average attempts', 'Success rate %'],
                $this->leads->deliveryPerformance($filters)->map(fn (array $row): array => array_values($row))->all(),
            ],
            ReportType::LeadQuality => $this->qualityTable($filters),
            ReportType::Leads => [self::LeadHeaders, $this->leadRows($filters, $includeContact)],
            ReportType::Custom => $this->customTable($custom ?? throw new InvalidArgumentException('A custom report table needs its report.'), $filters),
        };
    }

    /**
     * Named after the report type, or after a custom report's name.
     */
    public function filename(ReportType $type, ReportFilters $filters, ReportFormat $format, ?CustomReport $custom = null): string
    {
        $name = $custom === null ? str_replace('_', '-', $type->value) : (Str::slug($custom->name) ?: 'custom-report');

        return 'fynnhub-'.$name.'-'.$filters->from->toDateString().'-to-'.$filters->until->toDateString().'.'.$format->extension();
    }

    public function download(ReportType $type, ReportFilters $filters, ReportFormat $format, bool $includeContact = false, ?CustomReport $custom = null): Response
    {
        [$headers, $rows] = $this->table($type, $filters, $includeContact, $custom);
        $filename = $this->filename($type, $filters, $format, $custom);

        return $format === ReportFormat::Excel
            ? $this->spreadsheet->download($filename, $headers, $rows)
            : $this->csv->download($filename, $headers, $rows);
    }

    /**
     * The report written to a temporary file, which the caller removes.
     */
    public function toFile(ReportType $type, ReportFilters $filters, ReportFormat $format, ?CustomReport $custom = null): string
    {
        [$headers, $rows] = $this->table($type, $filters, custom: $custom);

        if ($format === ReportFormat::Excel) {
            return $this->spreadsheet->toFile($headers, $rows);
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'fli-csv-');
        $this->csv->write((string) $path, $headers, $rows);

        return $path;
    }

    /**
     * Every row of a custom report, then its totals.
     *
     * @return array{0: list<string>, 1: list<list<mixed>>}
     */
    private function customTable(CustomReport $report, ReportFilters $filters): array
    {
        $result = $this->custom->run($report, $filters);

        return [$result['columns'], [...$result['rows'], $result['totals']]];
    }

    /**
     * @return array{0: list<string>, 1: list<list<mixed>>}
     */
    private function qualityTable(ReportFilters $filters): array
    {
        $headers = ['Group', 'Leads', 'Average score'];

        foreach (LeadQualityReport::Rates as $label) {
            array_push($headers, $label, $label.' %');
        }

        $rows = $this->quality->bySource($filters)->map(fn (array $row): array => ['Source: '.$row['group'], ...array_slice(array_values($row), 1)])
            ->concat($this->quality->byScoreBand($filters)->map(fn (array $row): array => ['Score band: '.$row['group'], ...array_slice(array_values($row), 1)]))
            ->all();

        return [$headers, $rows];
    }

    /**
     * @return iterable<list<mixed>>
     */
    private function leadRows(ReportFilters $filters, bool $includeContact): iterable
    {
        foreach ($this->leadsInOrder($filters) as $lead) {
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
                self::amount($lead->requested_amount),
                $lead->distribution_status->getLabel(),
                EligibilityPolicy::reasonLabel($lead->distribution_reason),
                $lead->lms_record_id === null ? null : $lead->lms_record_type.' #'.$lead->lms_record_id,
                $lead->lms_milestone?->getLabel(),
                $lead->lms_outcome?->getLabel(),
                $lead->lms_status_label,
                $lead->lmsState?->assignee_name,
                self::amount($lead->lmsState?->approved_amount),
                self::amount($lead->lmsState?->disbursed_amount),
                $lead->website_lead_id,
                $lead->meta_lead_id,
                $lead->firstAttribution?->utm_source,
                $lead->firstAttribution?->utm_campaign,
            ];
        }
    }

    /**
     * The period's leads in the order they arrived, 500 at a time. Each page
     * starts where the last one ended (received time, then ID) rather than
     * at an offset, so a year of leads costs the same per page as a day.
     *
     * @return Generator<int, Lead>
     */
    private function leadsInOrder(ReportFilters $filters): Generator
    {
        $after = null;

        do {
            $page = $this->leads->leads($filters)
                ->with(['source', 'product', 'contact', 'lmsState', 'firstAttribution'])
                ->when($after, fn (Builder $query, array $after): Builder => $query
                    ->where('leads.received_at', '>=', $after[0])
                    ->where(fn (Builder $query): Builder => $query->where('leads.received_at', '>', $after[0])->orWhere('leads.id', '>', $after[1])))
                ->orderBy('leads.received_at')
                ->orderBy('leads.id')
                ->limit(self::PageSize)
                ->get();

            yield from $page;

            $last = $page->last();
            $after = $last instanceof Lead ? [$last->received_at, $last->getKey()] : null;
        } while ($page->count() === self::PageSize);
    }

    /**
     * Amounts are stored as exact decimals (strings); a spreadsheet needs a
     * number it can add up.
     */
    private static function amount(?string $amount): ?float
    {
        return $amount === null ? null : (float) $amount;
    }
}
