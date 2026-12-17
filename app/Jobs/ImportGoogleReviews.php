<?php

namespace App\Jobs;

use App\Models\ReputationSource;
use App\Services\Google\GoogleBusinessReviews;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a review source's reviews from its Google Business Profile
 * location on the long-running queue, after it is connected or when a
 * member asks for it.
 */
class ImportGoogleReviews implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $sourceId)
    {
        $this->onQueue('sync');
    }

    public function uniqueId(): string
    {
        return 'google-reviews:'.$this->sourceId;
    }

    public function handle(GoogleBusinessReviews $reviews): void
    {
        $source = ReputationSource::query()->withoutGlobalScopes()->find($this->sourceId);

        if ($source === null) {
            return;
        }

        TenantContext::run($source->organization_id, fn (): ?int => $reviews->import($source));
    }
}
