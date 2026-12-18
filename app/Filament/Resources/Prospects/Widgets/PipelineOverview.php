<?php

namespace App\Filament\Resources\Prospects\Widgets;

use App\Enums\ProspectStage;
use App\Models\Prospect;
use App\Services\Finance\BillingProfile;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

/**
 * The size of the agency's pipeline: open prospects and their monthly
 * value, weighted by each stage's win probability, and this month's wins.
 */
class PipelineOverview extends StatsOverviewWidget
{
    protected int|array|null $columns = ['md' => 2, 'xl' => 4];

    protected function getStats(): array
    {
        $open = Prospect::query()->open()->get(['stage', 'estimated_monthly_value', 'next_follow_up_at']);
        $won = Prospect::query()->where('stage', ProspectStage::Won)->where('won_at', '>=', now()->startOfMonth());

        $currency = BillingProfile::currentCurrency();

        return [
            Stat::make('Open prospects', Number::format($open->count()))
                ->description($open->filter(fn (Prospect $prospect): bool => $prospect->isFollowUpDue())->count().' follow-ups due'),
            Stat::make('Pipeline (monthly fees)', Number::currency((float) $open->sum('estimated_monthly_value'), $currency, precision: 0)),
            Stat::make('Weighted pipeline', Number::currency($open->sum(fn (Prospect $prospect): float => $prospect->weightedValue()), $currency, precision: 0))
                ->description('Value × chance of winning at each stage'),
            Stat::make('Won this month', Number::format((clone $won)->count()))
                ->description(Number::currency((float) (clone $won)->sum('estimated_monthly_value'), $currency, precision: 0).' a month'),
        ];
    }
}
