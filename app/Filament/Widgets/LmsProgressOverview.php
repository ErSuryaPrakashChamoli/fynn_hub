<?php

namespace App\Filament\Widgets;

use App\Enums\Permission;
use App\Filament\Widgets\Concerns\UsesDashboardFilters;
use App\Support\Tenancy\TenantContext;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;

/**
 * Delivery to the LMS, then the stages FYNN-ON reports. Each stage counts
 * the leads received in the date range that have reached it.
 */
class LmsProgressOverview extends StatsOverviewWidget
{
    use UsesDashboardFilters;

    protected static ?int $sort = 2;

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'Distribution and LMS progress';

    protected int|array|null $columns = ['sm' => 2, 'lg' => 4];

    public static function canView(): bool
    {
        return Gate::allows(Permission::ViewLeads->value);
    }

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $filters = $this->reportFilters();
        $totals = $this->report()->totals($filters);
        $share = fn (int $count): string => $totals['received'] === 0 ? '0% of leads' : round($count / $totals['received'] * 100, 1).'% of leads';

        return [
            Stat::make('Accepted by LMS', number_format($totals['delivered']))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->description($share($totals['delivered']))
                ->color('success'),
            Stat::make('Pending delivery', number_format($totals['pending']))
                ->icon(Heroicon::OutlinedClock)
                ->description('Waiting to be sent or retried')
                ->color($totals['pending'] > 0 ? 'warning' : 'gray'),
            Stat::make('Rejected or failed', number_format($totals['rejected'] + $totals['failed']))
                ->icon(Heroicon::OutlinedXCircle)
                ->description(number_format($totals['rejected']).' rejected, '.number_format($totals['failed']).' failed')
                ->color($totals['rejected'] + $totals['failed'] > 0 ? 'danger' : 'gray'),
            Stat::make('Not sent to LMS', number_format($totals['not_distributable'] + $totals['duplicate_in_lms']))
                ->icon(Heroicon::OutlinedNoSymbol)
                ->description(number_format($totals['duplicate_in_lms']).' already in LMS'),
            Stat::make('Assigned', number_format($totals['assigned']))
                ->icon(Heroicon::OutlinedUserPlus)
                ->description($share($totals['assigned'])),
            Stat::make('Under processing', number_format($totals['processing']))
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->description('Application or in process'),
            Stat::make('Approved', number_format($totals['approved']))
                ->icon(Heroicon::OutlinedHandThumbUp)
                ->description($share($totals['approved']))
                ->color('success'),
            Stat::make('Disbursed', number_format($totals['disbursed']))
                ->icon(Heroicon::OutlinedBanknotes)
                ->description(Number::currency($this->report()->disbursedAmount($filters), TenantContext::currency(), 'en_IN'))
                ->color('success'),
        ];
    }
}
