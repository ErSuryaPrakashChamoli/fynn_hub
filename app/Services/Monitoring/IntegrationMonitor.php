<?php

namespace App\Services\Monitoring;

use App\Enums\AlertSeverity;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\HealthStatus;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Enums\IntegrationType;
use App\Enums\MetaConnectionStatus;
use App\Models\InboundMessage;
use App\Models\IntegrationConnection;
use App\Models\IntegrationHealthCheck;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\MetaConnection;
use App\Models\Organization;
use App\Models\OutboundDelivery;
use App\Services\Lms\TenantLmsClient;
use App\Services\Meta\MetaGraphClient;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\WorkspaceScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * Checks every integration, records its health and raises or resolves the
 * matching alerts. Run every five minutes by `fynnhub:monitor`.
 */
class IntegrationMonitor
{
    public function __construct(
        private TenantLmsClient $lms,
        private MetaGraphClient $meta,
        private AlertManager $alerts,
    ) {}

    /**
     * Run the checks. Inside an organization: its LMS, website and Meta
     * checks plus the shared queue check. As the system (scheduler): every
     * active organization's checks, keyed "slug:integration", plus the
     * queue check once. The queue is checked first, so that it is checked
     * also when a check that needs it fails.
     *
     * @return array<string, IntegrationHealthCheck>
     */
    public function run(): array
    {
        if (TenantContext::has()) {
            return [...$this->runForCurrentTenant(), Integration::Queue->value => TenantContext::run(null, fn (): IntegrationHealthCheck => $this->checkQueue())];
        }

        $queue = $this->checkQueue();
        $checks = [];

        TenantContext::each(function (Organization $organization) use (&$checks): void {
            foreach ($this->runForCurrentTenant() as $integration => $check) {
                $checks[$organization->slug.':'.$integration] = $check;
            }
        });

        return [...$checks, Integration::Queue->value => $queue];
    }

    /**
     * The current organization's own integrations.
     *
     * @return array<string, IntegrationHealthCheck>
     */
    public function runForCurrentTenant(): array
    {
        return [
            Integration::Lms->value => $this->checkLms(),
            Integration::Website->value => $this->checkWebsite(),
            Integration::Meta->value => $this->checkMeta(),
        ];
    }

    /**
     * Every LMS: the organization's own and each client's, checked on its
     * own with its own alerts, and recorded as one check with the worst
     * status.
     */
    private function checkLms(): IntegrationHealthCheck
    {
        $own = $this->checkLmsOf(IntegrationConnection::forCurrentTenant(IntegrationType::Lms));
        $clients = IntegrationConnection::query()
            ->where('type', IntegrationType::Lms)
            ->whereNotNull('workspace_id')
            ->with('workspace')
            ->orderBy('workspace_id')
            ->get()
            ->map(fn (IntegrationConnection $connection): array => ['client' => (string) $connection->workspace?->name, ...$this->checkLmsOf($connection)]);

        if ($clients->isEmpty()) {
            return $this->record(Integration::Lms, $own['status'], $own['latency'], $own['message'], $own['details']);
        }

        $order = [HealthStatus::NotConfigured, HealthStatus::Up, HealthStatus::Degraded, HealthStatus::Down];
        $worst = collect([$own, ...$clients])
            ->pluck('status')
            ->sortByDesc(fn (HealthStatus $status): int => (int) array_search($status, $order, true))
            ->first();

        return $this->record(
            Integration::Lms,
            $worst,
            $own['latency'],
            implode(' ', [$own['message'], ...$clients->map(fn (array $check): string => $check['client'].': '.$check['message'])]),
            [...$own['details'], 'clients' => $clients->map(fn (array $check): array => ['client' => $check['client'], 'status' => $check['status']->value, ...$check['details']])->all()],
        );
    }

    /**
     * One LMS: the connection's, or the organization's when it has none.
     *
     * @return array{status: HealthStatus, latency: ?int, message: ?string, details: array<string, int>}
     */
    private function checkLmsOf(?IntegrationConnection $connection): array
    {
        $key = fn (string $key): string => IntegrationConnection::alertKey($key, $connection);
        $title = fn (string $title): string => IntegrationConnection::alertTitle($title, $connection);
        $leads = fn (): Builder => Lead::query()->withoutGlobalScope(WorkspaceScope::class)->servedBy(IntegrationType::Lms, $connection?->scope() ?? 0)->select('leads.id');
        $deliveries = fn (): Builder => OutboundDelivery::query()->where('target', DeliveryTarget::Lms)->whereIn('lead_id', $leads());

        $waiting = $deliveries()->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Retrying])->count();
        $failed = $deliveries()->where('status', DeliveryStatus::Failed)->where('completed_at', '>=', now()->subDay())->count();
        $heldEvents = InboundMessage::query()->where('channel', InboundChannel::LmsEvent)->where('status', InboundStatus::Held)->where('available_at', '<', now()->subMinutes(5))->whereIn('lead_id', $leads())->count();
        $details = ['waiting_deliveries' => $waiting, 'failed_deliveries_24h' => $failed, 'overdue_held_events' => $heldEvents];
        $lms = $this->lms->through($connection);

        if (! $lms->isConfigured()) {
            $waiting > 0
                ? $this->alerts->raise($key('lms.not_enabled'), AlertSeverity::Info, $title('Leads are waiting for the LMS integration'), $waiting.' lead(s) are queued for the LMS, but '.($connection?->workspace_id === null ? 'this organization has no enabled LMS connection' : 'the client\'s own LMS connection is switched off or incomplete').' (Configuration → Integrations).', Integration::Lms)
                : $this->alerts->resolve($key('lms.not_enabled'));

            return ['status' => HealthStatus::NotConfigured, 'latency' => null, 'message' => 'No enabled LMS connection. '.$waiting.' delivery(ies) waiting.', 'details' => $details];
        }

        $this->alerts->resolve($key('lms.not_enabled'));

        $health = $lms->health();

        if (! $health->successful()) {
            $this->alerts->raise($key('lms.down'), AlertSeverity::Critical, $title('The LMS API is not responding'), $health->error, Integration::Lms);

            return ['status' => HealthStatus::Down, 'latency' => $health->durationMs, 'message' => $health->error, 'details' => $details];
        }

        $this->alerts->resolve($key('lms.down'), 'LMS health check passed.');

        $backlog = $deliveries()
            ->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Retrying])
            ->where('created_at', '<', now()->subMinutes((int) config('fynnhub.monitoring.pending_delivery_minutes')))
            ->count();

        $backlog > 0
            ? $this->alerts->raise($key('lms.backlog'), AlertSeverity::Warning, $title('Leads are waiting too long for the LMS'), $backlog.' delivery(ies) older than '.config('fynnhub.monitoring.pending_delivery_minutes').' minutes.', Integration::Lms)
            : $this->alerts->resolve($key('lms.backlog'));

        $heldEvents > 0
            ? $this->alerts->raise($key('lms.held_events'), AlertSeverity::Warning, $title('LMS events are waiting for missing sequences'), $heldEvents.' held event(s) past the gap wait.', Integration::Lms)
            : $this->alerts->resolve($key('lms.held_events'));

        $status = $backlog > 0 || $failed > 0 || $heldEvents > 0 ? HealthStatus::Degraded : HealthStatus::Up;

        return ['status' => $status, 'latency' => $health->durationMs, 'message' => $status === HealthStatus::Up ? 'LMS API healthy.' : 'LMS reachable, with a backlog or failures.', 'details' => $details];
    }

    private function checkWebsite(): IntegrationHealthCheck
    {
        $source = LeadSource::findByCode(LeadSource::Website);
        $failures = InboundMessage::query()->where('channel', InboundChannel::Website)->where('status', InboundStatus::Failed)->where('received_at', '>=', now()->subHour())->count();
        $details = ['last_lead_at' => $source?->last_lead_at?->toIso8601String(), 'failed_requests_1h' => $failures];

        if ($source?->last_lead_at === null) {
            return $this->record(Integration::Website, HealthStatus::NotConfigured, null, 'No website lead received yet.', $details);
        }

        $failures > 0
            ? $this->alerts->raise('website.intake_failures', AlertSeverity::Warning, 'Website lead requests are failing', $failures.' failed request(s) in the last hour. The website will retry them.', Integration::Website)
            : $this->alerts->resolve('website.intake_failures');

        $silent = $this->isBusinessHours() && $source->last_lead_at->lt(now()->subHours((int) config('fynnhub.monitoring.website_silence_hours')));

        $silent
            ? $this->alerts->raise('website.silent', AlertSeverity::Warning, 'No website leads received recently', 'Last website lead '.$source->last_lead_at->diffForHumans().'. Check the website\'s push queue.', Integration::Website)
            : $this->alerts->resolve('website.silent');

        return $this->record(
            Integration::Website,
            $failures > 0 || $silent ? HealthStatus::Degraded : HealthStatus::Up,
            null,
            'Last website lead '.$source->last_lead_at->diffForHumans().'.',
            $details,
        );
    }

    private function checkMeta(): IntegrationHealthCheck
    {
        $connections = MetaConnection::query()->where('is_active', true)->get();

        if (! $this->meta->isConfigured() || $connections->isEmpty()) {
            return $this->record(Integration::Meta, HealthStatus::NotConfigured, null, 'No active Meta app or connection.', []);
        }

        $failures = InboundMessage::query()->where('channel', InboundChannel::MetaLead)->where('status', InboundStatus::Failed)->where('updated_at', '>=', now()->subDay())->count();
        $invalid = $connections->where('status', MetaConnectionStatus::Invalid)->count();
        $expiring = $connections->where('status', MetaConnectionStatus::Expiring)->count();

        $status = match (true) {
            $invalid > 0 => HealthStatus::Down,
            $expiring > 0 || $failures > 0 => HealthStatus::Degraded,
            default => HealthStatus::Up,
        };

        return $this->record(Integration::Meta, $status, null, $connections->count().' connection(s); '.$invalid.' invalid, '.$expiring.' expiring; '.$failures.' failed lead fetch(es) in 24 h.', [
            'connections' => $connections->count(),
            'invalid' => $invalid,
            'expiring' => $expiring,
            'failed_fetches_24h' => $failures,
        ]);
    }

    private function checkQueue(): IntegrationHealthCheck
    {
        $failedJobs = DB::table('failed_jobs')->count();
        $details = ['failed_jobs' => $failedJobs, 'driver' => config('queue.default')];

        $failedJobs >= (int) config('fynnhub.monitoring.failed_jobs_threshold')
            ? $this->alerts->raise('queue.failed_jobs', AlertSeverity::Warning, 'Background jobs have failed', $failedJobs.' failed job(s). Review them in Horizon.', Integration::Queue)
            : $this->alerts->resolve('queue.failed_jobs');

        $status = $failedJobs > 0 ? HealthStatus::Degraded : HealthStatus::Up;
        $message = 'Queue driver '.config('queue.default').'.';

        if (config('queue.default') === 'redis') {
            try {
                $masters = app(MasterSupervisorRepository::class)->all();
                $details['horizon_supervisors'] = count($masters);

                if ($masters === []) {
                    $status = HealthStatus::Down;
                    $message = 'Horizon is not running.';
                }
            } catch (Throwable $exception) {
                $status = HealthStatus::Down;
                $message = 'Redis is not reachable: '.$exception->getMessage();
            }
        } elseif (config('queue.default') === 'database') {
            $oldest = DB::table('jobs')->min('available_at');
            $details['pending_jobs'] = DB::table('jobs')->count();

            if ($oldest !== null && (int) $oldest < now()->subMinutes(10)->getTimestamp()) {
                $status = HealthStatus::Degraded;
                $message = 'Jobs have waited more than 10 minutes: is a queue worker running?';
            }
        }

        $status === HealthStatus::Down
            ? $this->alerts->raise('queue.down', AlertSeverity::Critical, 'Background job processing is down', $message, Integration::Queue)
            : $this->alerts->resolve('queue.down');

        return $this->record(Integration::Queue, $status, null, $message, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(Integration $integration, HealthStatus $status, ?int $latency, ?string $message, array $details): IntegrationHealthCheck
    {
        return IntegrationHealthCheck::query()->create([
            'integration' => $integration,
            'status' => $status,
            'latency_ms' => $latency,
            'message' => $message,
            'details' => $details,
            'checked_at' => now(),
        ]);
    }

    private function isBusinessHours(): bool
    {
        $hours = (array) config('fynnhub.monitoring.business_hours');
        $now = now()->setTimezone(TenantContext::organization()?->timezone ?? (string) config('fynnhub.monitoring.timezone'));

        return in_array($now->dayOfWeekIso, (array) $hours['days'], true)
            && $now->format('H:i') >= $hours['start']
            && $now->format('H:i') < $hours['end'];
    }
}
