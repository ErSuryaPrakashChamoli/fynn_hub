<?php

namespace App\Filament\Widgets;

use App\Enums\Permission;
use App\Filament\Widgets\Concerns\UsesDashboardFilters;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Gate;

class LeadsTrendChart extends ChartWidget
{
    use UsesDashboardFilters;

    protected static ?int $sort = 4;

    protected ?string $heading = 'Leads received per day';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = ['md' => 2, 'xl' => 2];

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
                    'tension' => 0.3,
                ],
            ],
            'labels' => array_map(fn (string $day): string => CarbonImmutable::parse($day)->format('d M'), array_keys($daily)),
        ];
    }
}
