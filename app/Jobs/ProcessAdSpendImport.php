<?php

namespace App\Jobs;

use App\Enums\ImportStatus;
use App\Models\AdSpendImport;
use App\Services\Ads\AdSpendImportManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Imports a spend export on the long-running queue. Running it again is
 * safe: each day and campaign is replaced, not added.
 */
class ProcessAdSpendImport implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 900;

    public int $uniqueFor = 3600;

    public function __construct(public int $adSpendImportId)
    {
        $this->onQueue('imports');
    }

    public function uniqueId(): string
    {
        return 'ad-spend-import:'.$this->adSpendImportId;
    }

    public function handle(AdSpendImportManager $manager): void
    {
        $import = AdSpendImport::query()->withoutGlobalScopes()->find($this->adSpendImportId);

        if ($import === null) {
            return;
        }

        TenantContext::run($import->organization_id, fn () => $manager->process($import));
    }

    public function failed(?Throwable $exception): void
    {
        $import = AdSpendImport::query()->withoutGlobalScopes()->find($this->adSpendImportId);

        if ($import === null || in_array($import->status, [ImportStatus::Completed, ImportStatus::Failed], true)) {
            return;
        }

        TenantContext::run($import->organization_id, fn () => app(AdSpendImportManager::class)->fail($import, 'The import stopped: '.($exception?->getMessage() ?? 'unknown error')));
    }
}
