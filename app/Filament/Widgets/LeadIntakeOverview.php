<?php

namespace App\Filament\Widgets;

use App\Enums\Permission;
use App\Filament\Widgets\Concerns\UsesDashboardFilters;
use App\Models\LeadSource;
use App\Services\Reports\ReportFilters;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

class LeadIntakeOverview extends StatsOverviewWidget
{
    use UsesDashboardFilters;

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'Lead intake';

    protected int|array|null $columns = ['md' => 3, 'xl' => 6];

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
        $bySource = $this->report()->bySource($filters)->keyBy('group');
        $sources = LeadSource::query()->whereIn('code', [LeadSource::Website, LeadSource::Facebook, LeadSource::Instagram])->pluck('id', 'code');
        $today = $this->report()->totals(new ReportFilters(CarbonImmutable::today(), CarbonImmutable::today()->endOfDay(), $filters->sourceId, $filters->productId));
        $range = $filters->from->format('d M').' – '.$filters->until->format('d M Y');

        return [
            Stat::make('Leads received', number_format($totals['received']))
                ->description($range)
                ->chart(array_values($this->report()->daily($filters)))
                ->color('primary'),
            Stat::make('Received today', number_format($today['received'])),
            Stat::make('Website', number_format((int) ($bySource[$sources[LeadSource::Website] ?? 0]['received'] ?? 0))),
            Stat::make('Facebook', number_format((int) ($bySource[$sources[LeadSource::Facebook] ?? 0]['received'] ?? 0))),
            Stat::make('Instagram', number_format((int) ($bySource[$sources[LeadSource::Instagram] ?? 0]['received'] ?? 0))),
            Stat::make('Repeat submissions', number_format($totals['repeated']))
                ->description('Leads submitted more than once'),
        ];
    }
}
