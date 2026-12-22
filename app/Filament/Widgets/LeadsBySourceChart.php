<?php

namespace App\Filament\Widgets;

use App\Enums\Permission;
use App\Filament\Support\ChartPalette;
use App\Filament\Widgets\Concerns\UsesDashboardFilters;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;

/**
 * Leads per source, most first: bars compare better than slices once there
 * are more than a handful of sources.
 */
class LeadsBySourceChart extends ChartWidget
{
    use UsesDashboardFilters;

    protected static ?int $sort = 4;

    protected ?string $heading = 'Leads by source';

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '260px';

    public static function canView(): bool
    {
        return Gate::allows(Permission::ViewLeads->value);
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $rows = $this->report()->bySource($this->reportFilters())->sortByDesc('received')->take(10);

        return [
            'datasets' => [
                [
                    'label' => 'Leads',
                    'data' => $rows->pluck('received')->all(),
                    'backgroundColor' => ChartPalette::Primary,
                    'borderRadius' => 4,
                    'maxBarThickness' => 18,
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
            'indexAxis' => 'y',
            'plugins' => ['legend' => ['display' => false]],
            'scales' => [
                'x' => ['beginAtZero' => true, 'border' => ['display' => false], 'ticks' => ['color' => ChartPalette::AxisText, 'precision' => 0]],
                'y' => ['grid' => ['display' => false], 'ticks' => ['color' => ChartPalette::AxisText]],
            ],
        ];
    }
}
