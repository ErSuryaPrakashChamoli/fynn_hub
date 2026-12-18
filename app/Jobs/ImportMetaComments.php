<?php

namespace App\Jobs;

use App\Models\ReputationSource;
use App\Services\Meta\MetaComments;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a Facebook or Instagram review source's comments and mentions
 * through its Meta Page on the long-running queue, after it is connected
 * or when a member asks for it.
 */
class ImportMetaComments implements ShouldBeUnique, ShouldQueue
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
        return 'meta-comments:'.$this->sourceId;
    }

    public function handle(MetaComments $comments): void
    {
        $source = ReputationSource::query()->withoutGlobalScopes()->find($this->sourceId);

        if ($source === null) {
            return;
        }

        TenantContext::run($source->organization_id, fn (): ?int => $comments->import($source));
    }
}
