<?php

namespace App\Jobs;

use App\Enums\AlertSeverity;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Models\InboundMessage;
use App\Services\Meta\MetaLeadFetcher;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fetches one Meta lead from the Graph API. Retried with backoff over about
 * an hour and a half; after that the inbox message stays "failed" and can be
 * replayed, or recovered with `php artisan fynnhub:meta-backfill`.
 */
class FetchMetaLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public int $inboundMessageId)
    {
        $this->onQueue('meta');
    }

    public function handle(MetaLeadFetcher $fetcher): void
    {
        $message = InboundMessage::query()->withoutGlobalScopes()->find($this->inboundMessageId);

        if ($message === null || in_array($message->status, [InboundStatus::Processed, InboundStatus::Rejected], true)) {
            return;
        }

        $message->forceFill(['status' => InboundStatus::Processing, 'attempts' => $message->attempts + 1])->save();

        $fetcher->fetch($message);
    }

    public function failed(?Throwable $exception): void
    {
        InboundMessage::query()->withoutGlobalScopes()->whereKey($this->inboundMessageId)->update([
            'status' => InboundStatus::Failed,
            'status_reason' => Str::limit('Fetching the lead failed: '.$exception?->getMessage(), 1000),
            'updated_at' => now(),
        ]);

        $organizationId = InboundMessage::query()->withoutGlobalScopes()->whereKey($this->inboundMessageId)->value('organization_id');

        TenantContext::run($organizationId, fn () => app(AlertManager::class)->raise('meta.lead_fetch_failed', AlertSeverity::Critical, 'Meta leads could not be fetched', $exception?->getMessage(), Integration::Meta));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['inbound:'.$this->inboundMessageId];
    }
}
