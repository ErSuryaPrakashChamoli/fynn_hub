<?php

namespace App\Jobs;

use App\Enums\AlertSeverity;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Models\InboundMessage;
use App\Services\Lms\LmsEventProcessor;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Applies one recorded LMS event. The event is already in the inbox, so a
 * failure here loses nothing: the message is marked failed, an alert is
 * raised and it can be replayed from the admin panel.
 */
class ProcessLmsEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $inboundMessageId, public bool $acceptGap = false)
    {
        $this->onQueue('lms-inbound');
    }

    public function handle(LmsEventProcessor $processor): void
    {
        $message = InboundMessage::query()->withoutGlobalScopes()->find($this->inboundMessageId);

        if ($message === null || ! in_array($message->status, [InboundStatus::Received, InboundStatus::Processing, InboundStatus::Held, InboundStatus::Failed], true)) {
            return;
        }

        // An LMS event is only ever applied inside the organization whose LMS sent it.
        if ($message->organization_id === null) {
            $message->forceFill(['status' => InboundStatus::Rejected, 'status_reason' => 'The event has no organization.', 'processed_at' => now()])->save();

            return;
        }

        TenantContext::run($message->organization_id, function () use ($message, $processor): void {
            $message->forceFill(['status' => InboundStatus::Processing, 'attempts' => $message->attempts + 1])->save();

            $processor->process($message, $this->acceptGap);
        });
    }

    public function failed(?Throwable $exception): void
    {
        InboundMessage::query()->withoutGlobalScopes()->whereKey($this->inboundMessageId)->update([
            'status' => InboundStatus::Failed,
            'status_reason' => Str::limit('Processing failed: '.$exception?->getMessage(), 1000),
            'updated_at' => now(),
        ]);

        $organizationId = InboundMessage::query()->withoutGlobalScopes()->whereKey($this->inboundMessageId)->value('organization_id');

        TenantContext::run($organizationId, fn () => app(AlertManager::class)->raise('lms.event_processing_failed', AlertSeverity::Warning, 'LMS events could not be processed', $exception?->getMessage(), Integration::Lms));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['inbound:'.$this->inboundMessageId];
    }
}
