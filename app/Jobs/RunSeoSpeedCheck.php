<?php

namespace App\Jobs;

use App\Enums\SeoSpeedCheckStatus;
use App\Models\SeoSpeedCheck;
use App\Services\Seo\PageSpeedClient;
use App\Services\Seo\SeoSpeedChecks;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one PageSpeed Insights check on the long-running queue (Google takes
 * up to a minute).
 */
class RunSeoSpeedCheck implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public int $uniqueFor = 3600;

    public function __construct(public int $seoSpeedCheckId)
    {
        $this->onQueue('sync');
    }

    public function uniqueId(): string
    {
        return 'seo-speed-check:'.$this->seoSpeedCheckId;
    }

    public function handle(SeoSpeedChecks $checks): void
    {
        $check = SeoSpeedCheck::query()->withoutGlobalScopes()->find($this->seoSpeedCheckId);

        if ($check === null) {
            return;
        }

        TenantContext::run($check->organization_id, fn () => $checks->run($check));
    }

    public function failed(?Throwable $exception): void
    {
        $check = SeoSpeedCheck::query()->withoutGlobalScopes()->find($this->seoSpeedCheckId);

        if ($check === null || $check->status !== SeoSpeedCheckStatus::Queued) {
            return;
        }

        $check->forceFill(['status' => SeoSpeedCheckStatus::Failed, 'error' => mb_substr('The check stopped: '.PageSpeedClient::redact($exception?->getMessage() ?? 'unknown error'), 0, 1000), 'checked_at' => now()])->save();
    }
}
