<?php

namespace App\Jobs;

use App\Enums\ImportStatus;
use App\Models\OutcomeImport;
use App\Services\Imports\OutcomeImportManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Records a sales outcome file on the long-running queue. Running it again
 * is safe: a step a lead has already reached, or the outcome it already
 * has, changes nothing.
 */
class ProcessOutcomeImport implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 900;

    public int $uniqueFor = 3600;

    public function __construct(public int $outcomeImportId)
    {
        $this->onQueue('imports');
    }

    public function uniqueId(): string
    {
        return 'outcome-import:'.$this->outcomeImportId;
    }

    public function handle(OutcomeImportManager $manager): void
    {
        $import = OutcomeImport::query()->withoutGlobalScopes()->find($this->outcomeImportId);

        if ($import === null) {
            return;
        }

        TenantContext::run($import->organization_id, fn () => $manager->process($import));
    }

    public function failed(?Throwable $exception): void
    {
        $import = OutcomeImport::query()->withoutGlobalScopes()->find($this->outcomeImportId);

        if ($import === null || in_array($import->status, [ImportStatus::Completed, ImportStatus::Failed], true)) {
            return;
        }

        TenantContext::run($import->organization_id, fn () => app(OutcomeImportManager::class)->fail($import, 'The import stopped: '.($exception?->getMessage() ?? 'unknown error')));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['outcome-import:'.$this->outcomeImportId];
    }
}
