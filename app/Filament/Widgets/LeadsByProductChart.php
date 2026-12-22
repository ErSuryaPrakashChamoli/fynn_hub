<?php

namespace App\Filament\Widgets;

use App\Enums\Permission;
use App\Filament\Support\ChartPalette;
use App\Filament\Widgets\Concerns\UsesDashboardFilters;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;

/**
 * Leads per product, split into those accepted by the LMS and the rest.
 */
class LeadsByProductChart extends ChartWidget
{
    use UsesDashboardFilters;

    protected static ?int $sort = 5;

    protected ?string $heading = 'Leads by loan product';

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
        $rows = $this->report()->byProduct($this->reportFilters())->take(10);

        return [
            'datasets' => [
                [
                    'label' => 'Accepted by LMS',
                    'data' => $rows->pluck('delivered')->all(),
                    'backgroundColor' => ChartPalette::Primary,
                    'maxBarThickness' => 18,
                ],
                [
                    'label' => 'Other leads',
                    'data' => $rows->map(fn (array $row): int => (int) $row['received'] - (int) $row['delivered'])->all(),
                    'backgroundColor' => ChartPalette::Secondary,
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
            'plugins' => ['legend' => ['position' => 'bottom', 'labels' => ['boxWidth' => 12, 'boxHeight' => 12]]],
            'scales' => [
                'x' => ['stacked' => true, 'border' => ['display' => false], 'ticks' => ['color' => ChartPalette::AxisText, 'precision' => 0]],
                'y' => ['stacked' => true, 'grid' => ['display' => false], 'ticks' => ['color' => ChartPalette::AxisText]],
            ],
        ];
    }
}
