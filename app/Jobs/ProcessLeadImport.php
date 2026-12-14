<?php

namespace App\Jobs;

use App\Models\LeadImport;
use App\Services\Imports\LeadImportManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Imports a spreadsheet on the long-running queue. If the worker stops
 * part-way, the next attempt resumes after the last recorded row.
 */
class ProcessLeadImport implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 900;

    public int $uniqueFor = 3600;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120];

    public function __construct(public int $leadImportId)
    {
        $this->onQueue('imports');
    }

    public function uniqueId(): string
    {
        return 'lead-import:'.$this->leadImportId;
    }

    public function handle(LeadImportManager $manager): void
    {
        $import = LeadImport::query()->withoutGlobalScopes()->find($this->leadImportId);

        if ($import === null) {
            return;
        }

        TenantContext::run($import->organization_id, fn () => $manager->process($import));
    }

    public function failed(?Throwable $exception): void
    {
        $import = LeadImport::query()->withoutGlobalScopes()->find($this->leadImportId);

        if ($import === null || $import->status->isFinished()) {
            return;
        }

        TenantContext::run($import->organization_id, fn () => app(LeadImportManager::class)->fail($import, 'The import stopped: '.($exception?->getMessage() ?? 'unknown error')));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['lead-import:'.$this->leadImportId];
    }
}
