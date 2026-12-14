<?php

namespace App\Jobs;

use App\Enums\PublicationStatus;
use App\Models\Publication;
use App\Services\Social\PublishingEngine;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Publishes one claimed post. It runs once: retries are scheduled by the
 * publishing engine, because a post that may have gone out must not be
 * sent again blindly.
 */
class PublishContent implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 900;

    public function __construct(public int $publicationId)
    {
        $this->onQueue('social');
    }

    public function uniqueId(): string
    {
        return 'publication:'.$this->publicationId;
    }

    public function handle(PublishingEngine $engine): void
    {
        $publication = Publication::query()->withoutGlobalScopes()->find($this->publicationId);

        if ($publication === null) {
            return;
        }

        TenantContext::run($publication->organization_id, fn () => $engine->publish($publication));
    }

    /**
     * The worker stopped mid-way: whether the post went out is unknown, so
     * a person checks it.
     */
    public function failed(?Throwable $exception): void
    {
        $publication = Publication::query()->withoutGlobalScopes()->find($this->publicationId);

        if ($publication === null || $publication->status !== PublicationStatus::Publishing) {
            return;
        }

        TenantContext::run($publication->organization_id, fn () => $publication->forceFill([
            'status' => PublicationStatus::AwaitingConfirmation,
            'last_error' => mb_substr('Publishing stopped: '.($exception?->getMessage() ?? 'unknown error'), 0, 1000),
        ])->save());
    }
}
