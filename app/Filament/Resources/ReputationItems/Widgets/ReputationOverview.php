<?php

namespace App\Filament\Resources\ReputationItems\Widgets;

use App\Services\Reputation\ReputationReport;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

/**
 * The last 90 days of reviews and mentions for the clients the member
 * sees: average rating, what needs a response, and how well the team kept
 * up.
 */
class ReputationOverview extends StatsOverviewWidget
{
    protected int|array|null $columns = ['md' => 2, 'xl' => 4];

    protected function getStats(): array
    {
        $summary = app(ReputationReport::class)->summary(CarbonImmutable::now()->subDays(90));

        return [
            Stat::make('Average rating', $summary['average_rating'] === null ? '—' : $summary['average_rating'].' ★')
                ->description(Number::format($summary['reviews']).' rated reviews in 90 days'),
            Stat::make('Needs a response', Number::format($summary['open']))
                ->description($summary['overdue'].' overdue')
                ->color($summary['overdue'] > 0 ? 'danger' : null),
            Stat::make('Negative', Number::format($summary['negative']))
                ->description('In 90 days'),
            Stat::make('Responded', $summary['response_rate'] === null ? '—' : $summary['response_rate'].'%')
                ->description($summary['median_response_hours'] === null ? 'Of those needing a response' : 'Typically within '.$summary['median_response_hours'].' hours'),
        ];
    }
}
