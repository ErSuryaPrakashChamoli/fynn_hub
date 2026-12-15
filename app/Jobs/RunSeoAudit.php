<?php

namespace App\Jobs;

use App\Enums\SeoAuditStatus;
use App\Models\SeoAudit;
use App\Services\Seo\SiteAuditor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Crawls a site on the long-running queue.
 */
class RunSeoAudit implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public int $uniqueFor = 3600;

    public function __construct(public int $seoAuditId)
    {
        $this->onQueue('sync');
    }

    public function uniqueId(): string
    {
        return 'seo-audit:'.$this->seoAuditId;
    }

    public function handle(SiteAuditor $auditor): void
    {
        $audit = SeoAudit::query()->withoutGlobalScopes()->find($this->seoAuditId);

        if ($audit === null) {
            return;
        }

        TenantContext::run($audit->organization_id, fn () => $auditor->run($audit));
    }

    public function failed(?Throwable $exception): void
    {
        $audit = SeoAudit::query()->withoutGlobalScopes()->find($this->seoAuditId);

        if ($audit === null || in_array($audit->status, [SeoAuditStatus::Completed, SeoAuditStatus::Failed], true)) {
            return;
        }

        TenantContext::run($audit->organization_id, fn () => app(SiteAuditor::class)->fail($audit, 'The audit stopped: '.($exception?->getMessage() ?? 'unknown error')));
    }
}
