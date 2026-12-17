<?php

namespace App\Services\Reports;

/**
 * One row of a profitability report: revenue, time and its cost, expenses,
 * and the margin left, from amounts in minor units.
 */
final class ProfitabilityFigures
{
    /**
     * @param  int  $revenue  minor units
     * @param  object|null  $time  {minutes, cost_minutes (minor units × 60), uncosted}
     * @param  int  $expenses  minor units
     * @return array{revenue: float, minutes: int, uncosted_minutes: int, time_cost: float, expenses: float, margin: float, margin_rate: ?float}
     */
    public static function from(int $revenue, ?object $time, int $expenses): array
    {
        $timeCost = (int) round(((float) ($time->cost_minutes ?? 0)) * 100 / 60);
        $margin = $revenue - $timeCost - $expenses;

        return [
            'revenue' => round($revenue / 100, 2),
            'minutes' => (int) ($time->minutes ?? 0),
            'uncosted_minutes' => (int) ($time->uncosted ?? 0),
            'time_cost' => round($timeCost / 100, 2),
            'expenses' => round($expenses / 100, 2),
            'margin' => round($margin / 100, 2),
            'margin_rate' => $revenue > 0 ? round($margin / $revenue * 100, 1) : null,
        ];
    }
}
