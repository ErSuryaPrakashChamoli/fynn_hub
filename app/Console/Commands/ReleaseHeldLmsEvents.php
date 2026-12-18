<?php

namespace App\Console\Commands;

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Services\Lms\LmsEventProcessor;
use App\Services\Lms\TenantLmsClient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

#[Signature('fynnhub:lms-release-held')]
#[Description('Apply LMS events held for a missing sequence once the gap wait has passed')]
class ReleaseHeldLmsEvents extends Command
{
    public function handle(LmsEventProcessor $processor, TenantLmsClient $lms): int
    {
        $held = InboundMessage::query()
            ->where('channel', InboundChannel::LmsEvent)
            ->where('status', InboundStatus::Held)
            ->where('available_at', '<=', now())
            ->get()
            ->groupBy('lead_id');

        foreach ($held as $leadId => $messages) {
            TenantContext::run($messages->first()->organization_id, fn () => $this->release($processor, $lms, $leadId, $messages));
        }

        $this->components->info('Released held events for '.$held->count().' lead(s).');

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, InboundMessage>  $messages
     */
    private function release(LmsEventProcessor $processor, TenantLmsClient $lms, int|string $leadId, Collection $messages): void
    {
        $lead = Lead::query()->find($leadId);

        if ($lead !== null && $lms->forLead($lead)->isConfigured()) {
            $remote = $lms->forLead($lead)->showLead($lead->central_lead_id);

            if ($remote->successful() && is_array($remote->get('state'))) {
                $processor->applySnapshot($lead, ['lms_record_type' => $remote->get('lms_record_type'), 'lms_record_id' => $remote->get('lms_record_id'), ...$remote->get('state')]);
            }
        }

        $messages
            ->sortBy(fn (InboundMessage $message): int => (int) ($message->decodedBody()['sequence'] ?? 0))
            ->each(fn (InboundMessage $message) => $processor->process($message->fresh(), acceptGap: true));
    }
}
