<?php

namespace App\Filament\Pages;

use App\Enums\DeliveryStatus;
use App\Enums\HealthStatus;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Enums\Permission;
use App\Models\HttpCallLog;
use App\Models\InboundMessage;
use App\Models\IntegrationHealthCheck;
use App\Models\MetaConnection;
use App\Models\OutboundDelivery;
use App\Services\Audit\AuditLogger;
use App\Services\Monitoring\IntegrationMonitor;
use App\Services\Monitoring\QueueStats;
use BackedEnum;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * One page for the health of every integration: the latest checks, outgoing
 * API calls, queues, backlogs and Meta tokens.
 */
class IntegrationMonitoring extends Page
{
    protected string $view = 'filament.pages.integration-monitoring';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static string|UnitEnum|null $navigationGroup = 'Monitoring';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Integration monitoring';

    public static function canAccess(): bool
    {
        return Gate::allows(Permission::ViewMonitoring->value);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('runChecks')
                ->label('Run checks now')
                ->icon(Heroicon::OutlinedArrowPath)
                ->action(function (IntegrationMonitor $monitor, AuditLogger $audit): void {
                    abort_unless(static::canAccess(), 403);

                    $monitor->run();
                    $audit->log('monitoring.checked', 'Integration checks run from the admin panel');

                    Notification::make()->title('Checks complete')->success()->send();
                }),
            Action::make('horizon')
                ->label('Open Horizon')
                ->icon(Heroicon::OutlinedQueueList)
                ->color('gray')
                ->url(fn (): string => url(config('horizon.path', 'horizon')), shouldOpenInNewTab: true)
                ->visible(fn (): bool => Gate::allows('viewHorizon')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $since = now()->subDay();
        $queues = app(QueueStats::class);

        return [
            'checks' => $this->checks(),
            'settings' => $this->settings(),
            'calls' => $this->calls($since),
            'recentErrors' => HttpCallLog::query()->where('successful', false)->latest('created_at')->limit(10)->get(),
            'queueSizes' => $queues->sizes(),
            'failedJobs' => $queues->failed(),
            'failedJobsToday' => $queues->failed(24),
            'backlog' => [
                'Deliveries waiting' => OutboundDelivery::query()->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Retrying])->count(),
                'Deliveries waiting over '.config('fynnhub.monitoring.pending_delivery_minutes').' min' => OutboundDelivery::query()
                    ->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Retrying])
                    ->where('created_at', '<', now()->subMinutes((int) config('fynnhub.monitoring.pending_delivery_minutes')))
                    ->count(),
                'Failed deliveries' => OutboundDelivery::query()->where('status', DeliveryStatus::Failed)->count(),
                'Held inbound messages' => InboundMessage::query()->where('status', InboundStatus::Held)->count(),
                'Failed inbound messages (24 h)' => InboundMessage::query()->where('status', InboundStatus::Failed)->where('received_at', '>=', $since)->count(),
            ],
            'metaConnections' => MetaConnection::query()->orderBy('name')->get(),
        ];
    }

    /**
     * @return Collection<string, array{integration: Integration, check: ?IntegrationHealthCheck, color: string}>
     */
    private function checks(): Collection
    {
        return collect(Integration::cases())->mapWithKeys(function (Integration $integration): array {
            $check = IntegrationHealthCheck::latestFor($integration);

            return [$integration->value => [
                'integration' => $integration,
                'check' => $check,
                'color' => match ($check?->status) {
                    HealthStatus::Up => 'success',
                    HealthStatus::Degraded => 'warning',
                    HealthStatus::Down => 'danger',
                    default => 'gray',
                },
            ]];
        });
    }

    /**
     * Whether each integration is switched on, without revealing any secret.
     *
     * @return array<string, string>
     */
    private function settings(): array
    {
        return [
            'LMS delivery' => config('fynnhub.lms.enabled')
                ? 'On ('.config('fynnhub.lms.driver').' driver'.(filled(config('fynnhub.lms.base_url')) ? ', '.parse_url((string) config('fynnhub.lms.base_url'), PHP_URL_HOST) : '').')'
                : 'Off: eligible leads wait as pending',
            'Website status push' => config('fynnhub.website.status_push.enabled') ? 'On' : 'Off: the website polls the status API',
            'Meta app' => filled(config('fynnhub.meta.app_id')) && filled(config('fynnhub.meta.app_secret')) ? 'Configured (Graph '.config('fynnhub.meta.graph_version').')' : 'Not configured',
            'Meta webhook verify token' => filled(config('fynnhub.meta.webhook_verify_token')) ? 'Set' : 'Not set',
            'Queue driver' => (string) config('queue.default'),
            'Alert email' => filled(config('fynnhub.monitoring.alert_email')) ? 'Set' : 'Not set',
        ];
    }

    /**
     * @return Collection<int, array{integration: string, total: int, failed: int, average_ms: int, last_success: ?string}>
     */
    private function calls(DateTimeInterface $since): Collection
    {
        return HttpCallLog::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('integration, COUNT(*) as total, SUM(CASE WHEN successful = 1 THEN 0 ELSE 1 END) as failed, AVG(duration_ms) as average_ms, MAX(CASE WHEN successful = 1 THEN created_at END) as last_success')
            ->groupBy('integration')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'integration' => Integration::tryFrom((string) $row->integration)?->getLabel() ?? (string) $row->integration,
                'total' => (int) $row->total,
                'failed' => (int) $row->failed,
                'average_ms' => (int) round((float) $row->average_ms),
                'last_success' => $row->last_success,
            ]);
    }
}
