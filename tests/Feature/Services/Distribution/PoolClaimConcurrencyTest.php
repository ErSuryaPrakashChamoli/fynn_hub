<?php

use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LeadPoolEntry;
use App\Models\Organization;
use App\Models\OutboundDelivery;
use App\Services\Distribution\DistributionEngine;
use App\Services\Distribution\PoolClaimService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/*
| A real race: 50 processes claim the same pool lead at the same moment.
| The in-memory database cannot be shared between processes, so this test
| builds its own SQLite file (write transactions take the lock at BEGIN,
| as MySQL takes the row lock at UPDATE) and removes it afterwards.
*/

beforeEach(function () {
    $this->databaseFile = tempnam(sys_get_temp_dir(), 'fli-pool-race-');
    $this->resultsDirectory = $this->databaseFile.'-results';
    mkdir($this->resultsDirectory);

    config([
        'database.connections.sqlite.database' => $this->databaseFile,
        'database.connections.sqlite.busy_timeout' => 30000,
        'database.connections.sqlite.journal_mode' => 'wal',
        'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
    ]);
    DB::purge('sqlite');

    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
});

afterEach(function () {
    DB::disconnect('sqlite');

    foreach (glob($this->resultsDirectory.'/*') ?: [] as $file) {
        unlink($file);
    }

    rmdir($this->resultsDirectory);

    foreach (['', '-wal', '-shm'] as $suffix) {
        if (is_file($this->databaseFile.$suffix)) {
            unlink($this->databaseFile.$suffix);
        }
    }
});

it('lets exactly one of 50 simultaneous claimers win a pool lead', function () {
    TenantContext::set(Organization::factory()->create());
    DistributionPolicy::factory()->openPool(maxPendingClaims: 5)->create();
    $lead = Lead::factory()->create();
    app(DistributionEngine::class)->route($lead);

    DB::disconnect('sqlite');
    $startAt = microtime(true) + 1.5;
    $children = [];

    foreach (range(1, 50) as $claimer) {
        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('Could not start a claimer process.');
        }

        if ($pid === 0) {
            try {
                while (microtime(true) < $startAt) {
                    usleep(100);
                }

                $result = app(PoolClaimService::class)->claim($lead->central_lead_id, 'E-'.$claimer, 'Employee '.$claimer);
                $outcome = $result->won ? 'won' : (string) $result->reason;
            } catch (Throwable $exception) {
                $outcome = 'error: '.$exception->getMessage();
            }

            file_put_contents($this->resultsDirectory.'/'.$claimer, $outcome);

            // Leave without running the test runner's shutdown handlers.
            pcntl_exec('/bin/true');
        }

        $children[] = $pid;
    }

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $outcomes = collect(range(1, 50))->mapWithKeys(fn (int $claimer): array => ['E-'.$claimer => (string) @file_get_contents($this->resultsDirectory.'/'.$claimer)]);
    $winner = $outcomes->search('won');

    expect($outcomes->countBy()->all())->toEqual(['won' => 1, 'already_claimed' => 49])
        ->and(LeadPoolEntry::query()->sole()->claimed_by_lms_employee_id)->toBe($winner)
        ->and($lead->distributionDecisions()->sole()->requested_lms_employee_id)->toBe($winner)
        ->and(OutboundDelivery::query()->where('event', 'lead.assign')->sole()->payload['lms_employee_id'])->toBe($winner);
})->skip(! function_exists('pcntl_fork'), 'Needs the pcntl extension to start real claimer processes.');
