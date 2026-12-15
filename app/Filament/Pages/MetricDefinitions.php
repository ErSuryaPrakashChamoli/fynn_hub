<?php

namespace App\Filament\Pages;

use App\Enums\DataSource;
use App\Enums\Feature;
use App\Enums\Metric;
use App\Enums\Permission;
use App\Services\Platform\Entitlements;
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
        $finance = app(Entitlements::class)->allows(Feature::Finance) && Gate::allows(Permission::ViewFinance->value);
        $shown = fn (DataSource $source): bool => $finance || ! $source->isFinance();

        return [
            'areas' => collect(Metric::cases())->filter(fn (Metric $metric): bool => $shown($metric->source()))->groupBy(fn (Metric $metric): string => $metric->area()),
            'sources' => app(DataFreshness::class)->describe(array_values(array_filter(DataSource::cases(), $shown))),
        ];
    }
}
