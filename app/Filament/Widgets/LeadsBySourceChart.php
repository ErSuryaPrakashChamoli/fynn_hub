<?php

namespace App\Filament\Widgets;

use App\Enums\Permission;
use App\Filament\Widgets\Concerns\UsesDashboardFilters;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;

class LeadsBySourceChart extends ChartWidget
{
    use UsesDashboardFilters;

    protected static ?int $sort = 5;

    protected ?string $heading = 'Leads by source';

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '260px';

    public static function canView(): bool
    {
        return Gate::allows(Permission::ViewLeads->value);
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $rows = $this->report()->bySource($this->reportFilters());

        return [
            'datasets' => [
                [
                    'label' => 'Leads',
                    'data' => $rows->pluck('received')->all(),
                    'backgroundColor' => ['#f59e0b', '#3b82f6', '#ec4899', '#10b981', '#8b5cf6', '#6b7280', '#ef4444', '#14b8a6', '#84cc16'],
                ],
            ],
            'labels' => $rows->pluck('name')->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'scales' => ['x' => ['display' => false], 'y' => ['display' => false]],
        ];
    }
}
