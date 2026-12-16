<?php

namespace App\Services\Reports;

use App\Enums\InvoiceStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\CreditNote;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\TimeEntry;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\Invoicing;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What each client earned the organization in a calendar month and what
 * serving it cost, in the organization's billing currency: revenue is
 * invoiced amounts before tax (issued in the month, voided invoices
 * excluded) less credit notes issued in the month; cost is members' time at the rate each entry kept plus
 * expenses for the client less tax claimed back. Amounts in other
 * currencies are counted, never converted; time without a cost rate is
 * shown as hours not costed. Time and expenses for no client are the
 * organization's overhead, shown to members who see every client.
 */
class ProfitabilityReport
{
    /**
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     * @return array{currency: string, rows: Collection<int, array{workspace_id: int, workspace: string, revenue: float, minutes: int, uncosted_minutes: int, time_cost: float, expenses: float, margin: float, margin_rate: ?float}>, overhead: ?array{minutes: int, uncosted_minutes: int, time_cost: float, expenses: float}, totals: array{revenue: float, minutes: int, uncosted_minutes: int, time_cost: float, expenses: float, margin: float, margin_rate: ?float}, net: ?float, other_currencies: array{invoices: int, expenses: int}}
     */
    public function forMonth(CarbonImmutable $month): array
    {
        $from = $month->startOfMonth()->toDateString();
        $until = $month->endOfMonth()->toDateString();
        $currency = BillingProfile::for(TenantContext::organization())->currency;
        $visible = TenantContext::workspaceIds();

        $invoices = Invoice::query()
            ->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid])
            ->whereDate('issue_date', '>=', $from)
            ->whereDate('issue_date', '<=', $until);
        $invoiced = (clone $invoices)->where('currency', $currency)
            ->selectRaw('workspace_id, SUM(subtotal) as total')
            ->groupBy('workspace_id')
            ->toBase()
            ->pluck('total', 'workspace_id');
        $credited = CreditNote::query()
            ->where('currency', $currency)
            ->whereDate('issue_date', '>=', $from)
            ->whereDate('issue_date', '<=', $until)
            ->selectRaw('workspace_id, SUM(subtotal) as total')
            ->groupBy('workspace_id')
            ->toBase()
            ->pluck('total', 'workspace_id');
        $revenue = $invoiced->keys()->merge($credited->keys())->unique()
            ->mapWithKeys(fn (int|string $workspaceId): array => [$workspaceId => Invoicing::decimal(Invoice::toMinor($invoiced->get($workspaceId)) - Invoice::toMinor($credited->get($workspaceId)))]);

        $time = TimeEntry::query()
            ->whereDate('worked_on', '>=', $from)
            ->whereDate('worked_on', '<=', $until)
            ->when($visible !== null, fn ($query) => $query->whereIn('workspace_id', $visible))
            ->selectRaw('workspace_id, SUM(minutes) as minutes')
            ->selectRaw('SUM(CASE WHEN hourly_cost IS NOT NULL AND cost_currency = ? THEN minutes * hourly_cost ELSE 0 END) as cost_minutes', [$currency])
            ->selectRaw('SUM(CASE WHEN hourly_cost IS NULL OR cost_currency <> ? THEN minutes ELSE 0 END) as uncosted', [$currency])
            ->groupBy('workspace_id')
            ->toBase()
            ->get()
            ->keyBy(fn (object $row): string => (string) ($row->workspace_id ?? ''));

        $expenses = Expense::query()
            ->whereDate('spent_on', '>=', $from)
            ->whereDate('spent_on', '<=', $until)
            ->when($visible !== null, fn ($query) => $query->whereIn('workspace_id', $visible));
        $spent = (clone $expenses)->where('currency', $currency)
            ->selectRaw('workspace_id, SUM(amount) - SUM(tax_amount) as total')
            ->groupBy('workspace_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) ($row->workspace_id ?? '') => $row->total]);

        $rows = collect(ClientRequestResource::workspaceOptions())
            ->map(function (string $name, int $id) use ($revenue, $time, $spent): array {
                $timeRow = $time->get((string) $id);

                return [
                    'workspace_id' => $id,
                    'workspace' => $name,
                    ...$this->figures(Invoice::toMinor($revenue->get($id)), $timeRow, Invoice::toMinor($spent->get((string) $id))),
                ];
            })
            ->values();

        $overhead = null;

        if ($visible === null) {
            $own = $this->figures(0, $time->get(''), Invoice::toMinor($spent->get('')));
            $overhead = ['minutes' => $own['minutes'], 'uncosted_minutes' => $own['uncosted_minutes'], 'time_cost' => $own['time_cost'], 'expenses' => $own['expenses']];
        }

        $revenueTotal = (int) round($rows->sum('revenue') * 100);
        $costTotal = (int) round(($rows->sum('time_cost') + $rows->sum('expenses')) * 100);

        return [
            'currency' => $currency,
            'rows' => $rows,
            'overhead' => $overhead,
            'totals' => [
                'revenue' => round($revenueTotal / 100, 2),
                'minutes' => (int) $rows->sum('minutes'),
                'uncosted_minutes' => (int) $rows->sum('uncosted_minutes'),
                'time_cost' => round((float) $rows->sum('time_cost'), 2),
                'expenses' => round((float) $rows->sum('expenses'), 2),
                'margin' => round(($revenueTotal - $costTotal) / 100, 2),
                'margin_rate' => $revenueTotal > 0 ? round(($revenueTotal - $costTotal) / $revenueTotal * 100, 1) : null,
            ],
            'net' => $overhead === null ? null : round(($revenueTotal - $costTotal - (int) round(($overhead['time_cost'] + $overhead['expenses']) * 100)) / 100, 2),
            'other_currencies' => [
                'invoices' => (clone $invoices)->where('currency', '!=', $currency)->count(),
                'expenses' => (clone $expenses)->where('currency', '!=', $currency)->count(),
            ],
        ];
    }

    /**
     * @return array{revenue: float, minutes: int, uncosted_minutes: int, time_cost: float, expenses: float, margin: float, margin_rate: ?float}
     */
    private function figures(int $revenue, ?object $time, int $expenses): array
    {
        $timeCost = (int) round(((float) ($time->cost_minutes ?? 0)) * 100 / 60);
        $margin = $revenue - $timeCost - $expenses;

        return [
            'revenue' => round($revenue / 100, 2),
            'minutes' => (int) ($time->minutes ?? 0),
            'uncosted_minutes' => (int) ($time->uncosted ?? 0),
            'time_cost' => round($timeCost / 100, 2),
            'expenses' => round($expenses / 100, 2),
            'margin' => round($margin / 100, 2),
            'margin_rate' => $revenue > 0 ? round($margin / $revenue * 100, 1) : null,
        ];
    }
}
