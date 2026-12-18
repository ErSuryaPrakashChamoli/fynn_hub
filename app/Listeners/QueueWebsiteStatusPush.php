<?php

namespace App\Listeners;

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Events\LeadStatusChanged;
use App\Models\OutboundDelivery;
use App\Services\Leads\LeadStatusPresenter;
use App\Services\Outbound\OutboundDispatcher;
use App\Services\Website\WebsiteStatusClient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Puts each status change of a website lead in the outbox for the website
 * (decision D17), in the same transaction as the change. Off until the
 * website exposes its status endpoint (requirement W2); until then the
 * website can poll GET /api/v1/leads/{id} or /api/v1/leads/changes.
 */
class QueueWebsiteStatusPush
{
    public function __construct(
        private LeadStatusPresenter $presenter,
        private OutboundDispatcher $dispatcher,
    ) {}

    public function handle(LeadStatusChanged $event): void
    {
        $lead = $event->lead;

        if (blank($lead->website_lead_id)) {
            return;
        }

        TenantContext::run($lead->organization_id, fn () => $this->queue($event));
    }

    private function queue(LeadStatusChanged $event): void
    {
        $lead = $event->lead;

        if (WebsiteStatusClient::connection($lead) === null) {
            return;
        }

        $change = $event->change;

        $delivery = OutboundDelivery::query()->firstOrCreate(
            ['idempotency_key' => 'fynnhub:'.$lead->central_lead_id.':status:'.$change->getKey()],
            [
                'target' => DeliveryTarget::Website,
                'lead_id' => $lead->getKey(),
                'event' => 'lead.status_changed',
                'payload' => [
                    'event' => 'lead.status_changed',
                    'event_id' => (string) Str::ulid(),
                    'schema_version' => '1',
                    'occurred_at' => $change->occurred_at->toIso8601String(),
                    // Increases with every change of every lead: the website keeps the highest it has seen per lead.
                    'sequence' => $change->getKey(),
                    'website_lead_id' => $lead->website_lead_id,
                    'change' => [
                        'kind' => $change->kind->value,
                        'status' => $change->to_value,
                        'label' => $change->label,
                    ],
                    'lead' => $this->presenter->present($lead, withHistory: false),
                ],
                'status' => DeliveryStatus::Pending,
            ],
        );

        if ($delivery->wasRecentlyCreated) {
            DB::afterCommit(fn () => $this->dispatcher->dispatch($delivery));
        }
    }
}
