<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Metric;
use App\Enums\Permission;
use App\Services\Reports\DataFreshness;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What every figure on the dashboards and reports means, how it is worked
 * out, where its data comes from and how fresh that data is.
 */
class MetricDefinitions extends Page
{
    protected string $view = 'filament.pages.metric-definitions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 99;

    protected static ?string $title = 'Metric definitions';

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ViewReports->value);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'areas' => collect(Metric::cases())->groupBy(fn (Metric $metric): string => $metric->area()),
            'sources' => app(DataFreshness::class)->describe(DataSource::cases()),
        ];
    }
}
