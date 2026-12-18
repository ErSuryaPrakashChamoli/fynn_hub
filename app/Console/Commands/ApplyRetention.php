<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Privacy\PersonalDataRetention;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('fynnhub:retention {--dry-run : Show what is due and change nothing, also where retention is not switched on yet}')]
#[Description('Erase the personal data of people whose retention period is over, in organizations that chose a period and switched it on')]
class ApplyRetention extends Command
{
    /**
     * Suspended organizations are included: what they decided about
     * personal data still holds. One organization's failure does not keep
     * the others waiting.
     */
    public function handle(PersonalDataRetention $retention): int
    {
        $failed = 0;

        foreach (TenantContext::run(null, fn () => Organization::query()->orderBy('id')->get()) as $organization) {
            try {
                $failed += TenantContext::run($organization, fn (): int => $this->option('dry-run') ? $this->show($organization, $retention) : $this->erase($organization, $retention));
            } catch (Throwable $exception) {
                report($exception);
                $this->components->error("{$organization->name}: {$exception->getMessage()}");
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function show(Organization $organization, PersonalDataRetention $retention): int
    {
        $report = $retention->report($organization);

        if ($report !== null) {
            $state = PersonalDataRetention::isOn($organization) ? 'switched on' : 'not switched on';
            $this->components->info("{$organization->name} ({$state}): {$this->counts($report)} due, from before {$report['cutoff']->toDateTimeString()} UTC. Nothing was changed.");
        }

        return 0;
    }

    private function erase(Organization $organization, PersonalDataRetention $retention): int
    {
        $done = $retention->apply($organization);

        if ($done !== null) {
            $this->components->info("{$organization->name}: {$this->counts($done)} erased, {$done['failed']} failed.");
        }

        return $done['failed'] ?? 0;
    }

    /**
     * @param  array<string, mixed>  $counts
     */
    private function counts(array $counts): string
    {
        return "{$counts['people']} person(s) with {$counts['leads']} lead(s), {$counts['import_rows']} failed import row(s), {$counts['uploads']} unused upload(s) and {$counts['requests']} request(s)";
    }
}
