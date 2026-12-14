<?php

namespace App\Filament\Widgets\Concerns;

use App\Services\Reports\LeadReport;
use App\Services\Reports\ReportFilters;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/**
 * Lead widgets follow the dashboard's date, source and product filters.
 */
trait UsesDashboardFilters
{
    use InteractsWithPageFilters;

    protected function reportFilters(): ReportFilters
    {
        return ReportFilters::fromArray($this->pageFilters);
    }

    protected function report(): LeadReport
    {
        return app(LeadReport::class);
    }
}
