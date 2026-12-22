<?php

namespace App\Filament\Widgets;

use App\Enums\Permission;
use App\Filament\Support\ChartPalette;
use App\Filament\Widgets\Concerns\UsesDashboardFilters;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;

class LeadsTrendChart extends ChartWidget
{
    use UsesDashboardFilters;

    protected static ?int $sort = 3;

    protected ?string $heading = 'Leads received per day';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '260px';

    public static function canView(): bool
    {
        return Gate::allows(Permission::ViewLeads->value);
    }

    protected function getType(): string
    {
        return 'line';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $daily = $this->report()->daily($this->reportFilters());

        return [
            'datasets' => [
                [
                    'label' => 'Leads',
                    'data' => array_values($daily),
                    'fill' => true,
                    'cubicInterpolationMode' => 'monotone',
                    'borderWidth' => 2,
                    'pointRadius' => 0,
                    'pointHoverRadius' => 5,
                ],
            ],
            'labels' => array_map(fn (string $day): string => CarbonImmutable::parse($day)->format('d M'), array_keys($daily)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'plugins' => ['legend' => ['display' => false]],
            'scales' => [
                'x' => ['grid' => ['display' => false], 'ticks' => ['color' => ChartPalette::AxisText, 'maxTicksLimit' => 10, 'maxRotation' => 0]],
                'y' => ['beginAtZero' => true, 'border' => ['display' => false], 'ticks' => ['color' => ChartPalette::AxisText, 'precision' => 0, 'maxTicksLimit' => 6]],
            ],
        ];
    }
}
