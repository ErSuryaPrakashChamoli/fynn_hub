<?php

namespace App\Services\Reports;

use App\Enums\InvoiceStatus;
use App\Enums\ProjectStatus;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\Service;
use App\Services\Finance\BillingProfile;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Margins per service for a month and per project to date, in the
 * organization's billing currency, on the rules of ProfitabilityReport:
 * revenue is invoiced amounts before tax less credit notes, cost is the
 * team's time at each entry's rate plus expenses less tax claimed back.
 *
 * A service earns its retainer invoices and the lines billed against its
 * agreements, and costs the time logged on its deliverables and the
 * expenses recorded for it. Client revenue and cost tied to no service are
 * shown on their own row, so the service rows add up to the clients'
 * totals. A project earns the invoices raised for its milestones and costs
 * the time and expenses recorded for it.
 */
class WorkProfitabilityReport
{
    /**
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     * @return array{currency: string, rows: Collection<int, array{service: string, revenue: float, minutes: int, uncosted_minutes: int, time_cost: float, expenses: float, margin: float, margin_rate: ?float}>}
     */
    public function byService(CarbonImmutable $month): array
    {
        $from = $month->startOfMonth()->toDateString();
        $until = $month->endOfMonth()->toDateString();
        $currency = BillingProfile::for(TenantContext::organization())->currency;
        $visible = TenantContext::workspaceIds();
        $agreementOf = DB::raw('COALESCE(invoice_lines.service_agreement_id, invoices.service_agreement_id)');

        $invoiced = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->leftJoin('service_agreements', 'service_agreements.id', '=', $agreementOf)
            ->where('invoices.organization_id', TenantContext::id())
            ->whereIn('invoices.status', [InvoiceStatus::Issued->value, InvoiceStatus::Paid->value])
            ->where('invoices.currency', $currency)
            ->whereDate('invoices.issue_date', '>=', $from)
            ->whereDate('invoices.issue_date', '<=', $until)
            ->when($visible !== null, fn (Builder $query) => $query->whereIn('invoices.workspace_id', $visible))
            ->selectRaw('service_agreements.service_id as service_id, SUM(invoice_lines.amount) as total')
            ->groupBy('service_agreements.service_id')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) ($row->service_id ?? '') => Invoice::toMinor($row->total)]);

        $credited = DB::table('credit_note_lines')
            ->join('credit_notes', 'credit_notes.id', '=', 'credit_note_lines.credit_note_id')
            ->join('invoice_lines', 'invoice_lines.id', '=', 'credit_note_lines.invoice_line_id')
            ->join('invoices', 'invoices.id', '=', 'credit_notes.invoice_id')
            ->leftJoin('service_agreements', 'service_agreements.id', '=', $agreementOf)
            ->where('credit_notes.organization_id', TenantContext::id())
            ->where('credit_notes.currency', $currency)
            ->whereDate('credit_notes.issue_date', '>=', $from)
            ->whereDate('credit_notes.issue_date', '<=', $until)
            ->when($visible !== null, fn (Builder $query) => $query->whereIn('credit_notes.workspace_id', $visible))
            ->selectRaw('service_agreements.service_id as service_id, SUM(credit_note_lines.amount) as total')
            ->groupBy('service_agreements.service_id')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) ($row->service_id ?? '') => Invoice::toMinor($row->total)]);

        $time = $this->time(DB::table('time_entries')
            ->leftJoin('deliverables', 'deliverables.id', '=', 'time_entries.deliverable_id')
            ->leftJoin('service_agreements', 'service_agreements.id', '=', 'deliverables.service_agreement_id')
            ->whereNotNull('time_entries.workspace_id')
            ->whereDate('time_entries.worked_on', '>=', $from)
            ->whereDate('time_entries.worked_on', '<=', $until)
            ->when($visible !== null, fn (Builder $query) => $query->whereIn('time_entries.workspace_id', $visible)), 'service_agreements.service_id', $currency);

        $spent = $this->expenses(DB::table('expenses')
            ->leftJoin('service_agreements', 'service_agreements.id', '=', 'expenses.service_agreement_id')
            ->whereNotNull('expenses.workspace_id')
            ->whereDate('expenses.spent_on', '>=', $from)
            ->whereDate('expenses.spent_on', '<=', $until)
            ->when($visible !== null, fn (Builder $query) => $query->whereIn('expenses.workspace_id', $visible)), 'service_agreements.service_id', $currency);

        $keys = $invoiced->keys()->merge($credited->keys())->merge($time->keys())->merge($spent->keys())->unique();
        $names = Service::query()->whereKey($keys->filter()->all())->pluck('name', 'id');

        $rows = $keys
            ->map(fn (string $key): array => [
                'service' => $key === '' ? 'Not tied to a service' : (string) ($names->get((int) $key) ?? 'Service #'.$key),
                ...ProfitabilityFigures::from(($invoiced->get($key) ?? 0) - ($credited->get($key) ?? 0), $time->get($key), $spent->get($key) ?? 0),
            ])
            ->sortBy(fn (array $row): array => [$row['service'] === 'Not tied to a service' ? 1 : 0, -$row['revenue'], $row['service']])
            ->values();

        return ['currency' => $currency, 'rows' => $rows];
    }

    /**
     * Projects that are not cancelled, open ones first, with what they have
     * earned and cost so far.
     *
     * @return array{currency: string, rows: Collection<int, array{project: string, workspace: string, status: ProjectStatus, budget: ?float, budget_currency: string, revenue: float, minutes: int, uncosted_minutes: int, time_cost: float, expenses: float, margin: float, margin_rate: ?float}>}
     */
    public function byProject(int $limit = 100): array
    {
        $currency = BillingProfile::for(TenantContext::organization())->currency;
        $projects = Project::query()
            ->where('status', '!=', ProjectStatus::Cancelled)
            ->with('workspace')
            ->orderByRaw('CASE WHEN completed_at IS NULL THEN 0 ELSE 1 END')
            ->latest('id')
            ->limit($limit)
            ->get();
        $ids = $projects->modelKeys();

        $invoiced = DB::table('project_milestones')
            ->join('invoices', 'invoices.id', '=', 'project_milestones.invoice_id')
            ->whereIn('project_milestones.project_id', $ids)
            ->whereIn('invoices.status', [InvoiceStatus::Issued->value, InvoiceStatus::Paid->value])
            ->where('invoices.currency', $currency)
            ->selectRaw('project_milestones.project_id as project_id, SUM(invoices.subtotal) as total')
            ->groupBy('project_milestones.project_id')
            ->pluck('total', 'project_id');

        $credited = DB::table('project_milestones')
            ->join('credit_notes', 'credit_notes.invoice_id', '=', 'project_milestones.invoice_id')
            ->whereIn('project_milestones.project_id', $ids)
            ->where('credit_notes.currency', $currency)
            ->selectRaw('project_milestones.project_id as project_id, SUM(credit_notes.subtotal) as total')
            ->groupBy('project_milestones.project_id')
            ->pluck('total', 'project_id');

        $time = $this->time(DB::table('time_entries')->whereIn('time_entries.project_id', $ids), 'time_entries.project_id', $currency);
        $spent = $this->expenses(DB::table('expenses')->whereIn('expenses.project_id', $ids), 'expenses.project_id', $currency);

        $rows = $projects->map(fn (Project $project): array => [
            'project' => $project->name,
            'workspace' => (string) $project->workspace?->name,
            'status' => $project->status,
            'budget' => $project->budget === null ? null : (float) $project->budget,
            'budget_currency' => $project->currency ?: $currency,
            ...ProfitabilityFigures::from(
                Invoice::toMinor($invoiced->get($project->getKey())) - Invoice::toMinor($credited->get($project->getKey())),
                $time->get((string) $project->getKey()),
                $spent->get((string) $project->getKey()) ?? 0,
            ),
        ])->values();

        return ['currency' => $currency, 'rows' => $rows];
    }

    /**
     * Minutes, cost in minor units × 60 and minutes without a cost rate, per
     * value of the grouping column ('' when none).
     *
     * @return Collection<string, object>
     */
    private function time(Builder $query, string $groupBy, string $currency): Collection
    {
        return $query
            ->where('time_entries.organization_id', TenantContext::id())
            ->selectRaw("{$groupBy} as grouping_key, SUM(time_entries.minutes) as minutes")
            ->selectRaw('SUM(CASE WHEN time_entries.hourly_cost IS NOT NULL AND time_entries.cost_currency = ? THEN time_entries.minutes * time_entries.hourly_cost ELSE 0 END) as cost_minutes', [$currency])
            ->selectRaw('SUM(CASE WHEN time_entries.hourly_cost IS NULL OR time_entries.cost_currency <> ? THEN time_entries.minutes ELSE 0 END) as uncosted', [$currency])
            ->groupBy($groupBy)
            ->get()
            ->keyBy(fn (object $row): string => (string) ($row->grouping_key ?? ''));
    }

    /**
     * Expenses less tax claimed back, in minor units, per value of the
     * grouping column ('' when none).
     *
     * @return Collection<string, int>
     */
    private function expenses(Builder $query, string $groupBy, string $currency): Collection
    {
        return $query
            ->where('expenses.organization_id', TenantContext::id())
            ->where('expenses.currency', $currency)
            ->selectRaw("{$groupBy} as grouping_key, SUM(expenses.amount) - SUM(expenses.tax_amount) as total")
            ->groupBy($groupBy)
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) ($row->grouping_key ?? '') => Invoice::toMinor($row->total)]);
    }
}
