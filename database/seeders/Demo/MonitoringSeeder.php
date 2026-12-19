<?php

namespace Database\Seeders\Demo;

use App\Enums\AlertSeverity;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Models\InboundMessage;
use App\Models\ReconciliationRun;
use App\Services\Monitoring\AlertManager;
use App\Services\Monitoring\IntegrationMonitor;

/**
 * Monitoring: health checks of the demo's integrations, alerts in each
 * state, and the nightly comparison with the LMS.
 */
class MonitoringSeeder extends DemoModuleSeeder
{
    public function guide(): array
    {
        return [
            'Monitoring → Integration monitoring, Alerts, Reconciliation' => 'Health checks; alerts that are open, seen by someone, and resolved; nightly checks against the LMS',
            'Integrations → Deliveries, Inbox' => 'Every lead sent to the LMS, one still retrying after an outage; three messages received',
            'Administration → Audit log' => 'Who did what, for everything the demo did',
        ];
    }

    public function run(): void
    {
        $alerts = app(AlertManager::class);
        $by = $this->member('operations');

        $this->at($this->daysAgo(21, '10:40'), fn () => $alerts->raise('demo.lms_slow', AlertSeverity::Warning, 'The LMS answers slowly', 'Sample: the last ten calls took 8 seconds on average.', Integration::Lms));
        $this->at($this->daysAgo(21, '11:30'), fn () => $alerts->resolve('demo.lms_slow', 'Back to normal'));

        $seen = $this->at($this->daysAgo(2, '09:20'), fn () => $alerts->raise('demo.meta_token', AlertSeverity::Critical, 'The Meta access token was refused', 'Sample: reconnect the account under Integrations → Meta.', Integration::Meta));
        $this->at($this->daysAgo(2, '09:45'), fn () => $alerts->acknowledge($seen, $by));

        foreach ([3, 2, 1] as $daysAgo) {
            $this->at($this->daysAgo($daysAgo, '03:30'), fn () => ReconciliationRun::query()->create([
                'status' => 'completed',
                'started_at' => now(),
                'finished_at' => now()->addSeconds(14),
                'checked' => 40 + $daysAgo * 3,
                'mismatches' => $daysAgo === 2 ? 1 : 0,
                'updated' => $daysAgo === 2 ? 1 : 0,
            ]));
        }

        $this->inbox();

        app(IntegrationMonitor::class)->runForCurrentTenant();
    }

    /**
     * What arrived at the API: taken in, refused and waiting.
     */
    private function inbox(): void
    {
        foreach ([
            [3, InboundChannel::Website, 'api/v1/website/leads', 'lead.created', InboundStatus::Processed, null, true, 201],
            [2, InboundChannel::Partner, 'api/v1/leads', null, InboundStatus::Rejected, 'Sample: the signature did not match. Check the partner\'s secret.', false, 401],
            [1, InboundChannel::LmsEvent, 'api/v1/lms/events', 'lead.status_changed', InboundStatus::Rejected, 'Sample: no lead with this ID.', true, 422],
        ] as $number => [$daysAgo, $channel, $path, $event, $status, $reason, $signed, $answer]) {
            $this->at($this->daysAgo($daysAgo, '13:10'), fn () => InboundMessage::query()->create([
                'channel' => $channel,
                'idempotency_key' => 'demo-inbox-'.$number,
                'event' => $event,
                'method' => 'POST',
                'path' => $path,
                'body' => '{"sample":true}',
                'signature_valid' => $signed,
                'status' => $status,
                'status_reason' => $reason,
                'attempts' => 1,
                'response_status' => $answer,
                'received_at' => now(),
                'processed_at' => now(),
            ]));
        }
    }
}
