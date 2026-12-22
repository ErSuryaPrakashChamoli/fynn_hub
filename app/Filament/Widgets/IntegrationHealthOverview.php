<?php

namespace App\Filament\Widgets;

use App\Enums\AlertStatus;
use App\Enums\HealthStatus;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Enums\Permission;
use App\Models\Alert;
use App\Models\HttpCallLog;
use App\Models\InboundMessage;
use App\Models\IntegrationHealthCheck;
use App\Models\Lead;
use App\Models\User;
use App\Services\Monitoring\QueueStats;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Current integration state. Not affected by the dashboard filters.
 */
class IntegrationHealthOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 7;

    protected ?string $heading = 'Integration health';

    protected ?string $description = 'Now and the last 24 hours. Not affected by the filters above.';

    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return Gate::allows(Permission::ViewMonitoring->value);
    }

    /**
     * Platform administrators see two more figures: full rows either way.
     *
     * @return array<string, int>
     */
    protected function getColumns(): array
    {
        return ['md' => 2, 'xl' => count($this->getCachedStats()) % 4 === 0 ? 4 : 3];
    }

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $since = now()->subDay();
        $queues = app(QueueStats::class);
        $showsPlatformQueues = Auth::user() instanceof User && Auth::user()->isPlatformAdmin();
        $pending = $showsPlatformQueues ? $queues->pending() : null;
        $failedCalls = HttpCallLog::query()->where('created_at', '>=', $since)->where('successful', false)->count();
        $failedWebhooks = InboundMessage::query()
            ->where('received_at', '>=', $since)
            ->whereIn('channel', [InboundChannel::LmsEvent, InboundChannel::MetaWebhook, InboundChannel::MetaLead])
            ->whereIn('status', [InboundStatus::Failed, InboundStatus::Rejected])
            ->count();
        $failedJobs = $showsPlatformQueues ? $queues->failed() : 0;
        $openAlerts = Alert::query()->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])->count();
        $lastSync = Lead::query()->max('lms_synced_at');
        $unhealthy = collect(Integration::cases())
            ->map(fn (Integration $integration): ?IntegrationHealthCheck => IntegrationHealthCheck::latestFor($integration))
            ->filter(fn (?IntegrationHealthCheck $check): bool => $check !== null && in_array($check->status, [HealthStatus::Down, HealthStatus::Degraded], true))
            ->map(fn (IntegrationHealthCheck $check): string => $check->integration->getLabel())
            ->values();

        return [
            Stat::make('Integrations', $unhealthy->isEmpty() ? 'Healthy' : $unhealthy->count().' need attention')
                ->icon(Heroicon::OutlinedPuzzlePiece)
                ->description($unhealthy->isEmpty() ? 'As of the last check' : $unhealthy->implode(', '))
                ->color($unhealthy->isEmpty() ? 'success' : 'danger'),
            Stat::make('Failed API calls', number_format($failedCalls))
                ->icon(Heroicon::OutlinedCloudArrowUp)
                ->description('Outgoing, last 24 hours')
                ->color($failedCalls > 0 ? 'danger' : 'gray'),
            Stat::make('Failed webhooks', number_format($failedWebhooks))
                ->icon(Heroicon::OutlinedArrowDownOnSquare)
                ->description('LMS and Meta, last 24 hours')
                ->color($failedWebhooks > 0 ? 'danger' : 'gray'),
            ...($showsPlatformQueues ? [
                Stat::make('Pending jobs', $pending === null ? 'Unavailable' : number_format($pending))
                    ->icon(Heroicon::OutlinedQueueList)
                    ->description($pending === null ? 'Queue backend unreachable' : 'Waiting in the queues, all organizations')
                    ->color($pending === null ? 'danger' : 'gray'),
                Stat::make('Failed jobs', number_format($failedJobs))
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->description('All organizations')
                    ->color($failedJobs > 0 ? 'danger' : 'gray'),
            ] : []),
            Stat::make('Last LMS update', $lastSync === null ? 'Never' : now()->parse($lastSync)->diffForHumans())
                ->icon(Heroicon::OutlinedArrowPath)
                ->description(number_format($openAlerts).' open alert(s)')
                ->color($openAlerts > 0 ? 'warning' : 'gray'),
        ];
    }
}
