<?php

namespace App\Services\Clients;

use App\Enums\ClientReportStatus;
use App\Models\ClientReport;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiDraftFailed;
use App\Services\Audit\AuditLogger;
use App\Services\Reports\ClientOverviewReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Monthly client reports. Preparing one freezes the month's figures, and
 * the month before for comparison, from the same calculations as the
 * clients overview; the team writes the summary, optionally starting from
 * an AI draft that is given those figures and nothing else, and publishes
 * it for the client's users. The figures the client reads come from
 * FynnHub's records, never from the AI's text.
 */
class ClientReports
{
    public function __construct(
        private ClientOverviewReport $overview,
        private AiAssistant $ai,
        private AuditLogger $audit,
    ) {}

    /**
     * Prepare the report of a client for a month that has started.
     *
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     */
    public function prepare(Workspace $workspace, CarbonImmutable $month, User $actor): ClientReport
    {
        $month = $month->startOfMonth();

        if ($month->isAfter(CarbonImmutable::now(TenantContext::timezone())->startOfMonth())) {
            throw ValidationException::withMessages(['month' => 'A report can be prepared for this month or an earlier one.']);
        }

        if (ClientReport::query()->where('workspace_id', $workspace->getKey())->whereDate('month', $month->toDateString())->exists()) {
            throw ValidationException::withMessages(['month' => "{$workspace->name} already has a report for {$month->format('F Y')}."]);
        }

        $report = ClientReport::query()->create([
            'workspace_id' => $workspace->getKey(),
            'month' => $month->toDateString(),
            'status' => ClientReportStatus::Draft,
            'figures' => $this->figures($workspace, $month),
            'figures_at' => now(),
            'prepared_by_user_id' => $actor->getKey(),
        ]);

        $this->audit->log('client_report.prepared', "Report for {$workspace->name}, {$month->format('F Y')}, prepared", $report, user: $actor);

        return $report;
    }

    /**
     * Take the figures again, for a draft whose month has moved on or
     * whose records were corrected.
     */
    public function refreshFigures(ClientReport $report, User $actor): void
    {
        $this->ensureDraft($report);

        $report->forceFill(['figures' => $this->figures($report->workspace, $report->month), 'figures_at' => now()])->save();
        $this->audit->log('client_report.refreshed', "Figures of the {$report->month->format('F Y')} report refreshed", $report, user: $actor);
    }

    /**
     * An AI draft of the summary, to be read and edited before it is saved.
     * Nothing is saved here.
     */
    public function suggestSummary(ClientReport $report, User $actor, ?string $guidance = null): string
    {
        $this->ensureDraft($report);

        try {
            return trim($this->ai->draft('client_report.summary', ClientReportPrompt::for($report, mb_substr(trim((string) $guidance), 0, 500)), $report, $actor));
        } catch (AiDraftFailed $failure) {
            throw ValidationException::withMessages(['summary' => $failure->getMessage()]);
        }
    }

    public function saveSummary(ClientReport $report, string $summary, User $actor): void
    {
        $this->ensureDraft($report);

        $report->forceFill(['summary' => trim($summary)])->save();
        $this->audit->log('client_report.written', "Summary of the {$report->month->format('F Y')} report saved", $report, user: $actor);
    }

    /**
     * Let the client's users read the report.
     */
    public function publish(ClientReport $report, User $actor): void
    {
        $this->ensureDraft($report);

        if (blank($report->summary)) {
            throw ValidationException::withMessages(['summary' => 'Write the summary before publishing.']);
        }

        $report->forceFill([
            'status' => ClientReportStatus::Published,
            'published_by_user_id' => $actor->getKey(),
            'published_at' => now(),
        ])->save();
        $this->audit->log('client_report.published', "Report for {$report->workspace->name}, {$report->month->format('F Y')}, published", $report, user: $actor);
    }

    /**
     * Take a published report back to draft, for a correction.
     */
    public function withdraw(ClientReport $report, User $actor): void
    {
        if (! $report->isPublished()) {
            throw ValidationException::withMessages(['status' => 'Only a published report can be withdrawn.']);
        }

        $report->forceFill(['status' => ClientReportStatus::Draft, 'published_by_user_id' => null, 'published_at' => null])->save();
        $this->audit->log('client_report.withdrawn', "Report for {$report->workspace->name}, {$report->month->format('F Y')}, withdrawn", $report, user: $actor);
    }

    /**
     * The report's figures as lines of label, this month and the month
     * before, formatted for reading. Only modules the plan included when
     * the report was prepared are listed.
     *
     * @param  array{modules: array<string, bool>, current: array<string, mixed>, previous: array<string, mixed>}  $figures
     * @return list<array{label: string, current: string, previous: string}>
     */
    public static function lines(array $figures): array
    {
        $current = $figures['current'];
        $previous = $figures['previous'];
        $modules = $figures['modules'];
        $line = fn (string $label, string $key): array => ['label' => $label, 'current' => self::count($current[$key] ?? null), 'previous' => self::count($previous[$key] ?? null)];

        $lines = [
            $line('Leads received', 'received'),
            $line('Leads accepted by the LMS', 'delivered'),
            $line('Leads approved', 'approved'),
            $line('Leads disbursed', 'disbursed'),
        ];

        if ($modules['ads'] ?? false) {
            $currencies = array_unique([...array_keys($current['spend'] ?? []), ...array_keys($previous['spend'] ?? [])]);
            sort($currencies);

            foreach ($currencies as $currency) {
                $lines[] = ['label' => "Ad spend ({$currency})", 'current' => self::money($current['spend'][$currency] ?? 0), 'previous' => self::money($previous['spend'][$currency] ?? 0)];
                $lines[] = ['label' => "Cost per lead from ads ({$currency})", 'current' => self::money($current['cost_per_lead'][$currency] ?? null), 'previous' => self::money($previous['cost_per_lead'][$currency] ?? null)];
            }

            if ($currencies === []) {
                $lines[] = ['label' => 'Ad spend', 'current' => 'none recorded', 'previous' => 'none recorded'];
            }
        }

        if ($modules['delivery'] ?? false) {
            $lines[] = $line('Deliverables promised', 'committed');
            $lines[] = $line('Deliverables delivered', 'done');
            $lines[] = $line('Deliverables overdue', 'overdue');
        }

        if ($modules['social'] ?? false) {
            $lines[] = $line('Posts published', 'posts');
        }

        if ($modules['marketing'] ?? false) {
            $lines[] = $line('Marketing messages sent', 'messages');
        }

        $lines[] = $line('Requests open when prepared', 'open_requests');

        return $lines;
    }

    /**
     * @return array{modules: array<string, bool>, current: array<string, mixed>, previous: array<string, mixed>}
     */
    private function figures(Workspace $workspace, CarbonImmutable $month): array
    {
        $row = function (CarbonImmutable $month) use ($workspace): array {
            $row = $this->overview->rows($month)->firstWhere('workspace_id', $workspace->getKey());

            if ($row === null) {
                throw ValidationException::withMessages(['workspace_id' => "{$workspace->name} is not an active client you can report on."]);
            }

            unset($row['workspace_id'], $row['workspace']);

            return $row;
        };

        return [
            'modules' => $this->overview->modules(),
            'current' => $row($month),
            'previous' => $row($month->subMonthNoOverflow()),
        ];
    }

    private function ensureDraft(ClientReport $report): void
    {
        if ($report->isPublished()) {
            throw ValidationException::withMessages(['status' => 'This report is published: withdraw it first to change it.']);
        }
    }

    private static function count(mixed $value): string
    {
        return $value === null ? '—' : number_format((int) $value);
    }

    private static function money(mixed $value): string
    {
        return $value === null ? '—' : number_format((float) $value, 2);
    }
}
