<?php

use App\Enums\ApiClientKind;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\DatabaseMigrations;

/*
| Intake retries only as the outermost transaction (after a deadlock MySQL
| rolls back the whole transaction), so these tests run without the
| wrapping transaction of LazilyRefreshDatabase.
*/
uses(DatabaseMigrations::class);

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    TenantContext::set($this->organization);
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $source = LeadSource::findByCode('dsa');
    $source->update(['is_active' => true]);
    $this->partner = issueApiClient(ApiClientKind::Partner, $source);
    $this->attempts = 0;
});

/**
 * Make creating a lead fail the first $failures times with $exception.
 */
function failLeadCreation(int $failures, Throwable $exception): void
{
    Lead::creating(function () use ($failures, $exception): void {
        test()->attempts++;

        if (test()->attempts <= $failures) {
            throw $exception;
        }
    });
}

it('retries an intake that lost a deadlock to a concurrent one', function () {
    failLeadCreation(2, new DeadlockException('Deadlock found when trying to get lock; try restarting transaction', 40001));

    signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertCreated();

    expect(Lead::query()->count())->toBe(1)
        ->and($this->attempts)->toBe(3);
});

it('gives up after three deadlocks and leaves the enquiry for a retry', function () {
    failLeadCreation(3, new DeadlockException('Deadlock found when trying to get lock; try restarting transaction', 40001));

    signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertServerError();

    expect(Lead::query()->count())->toBe(0)
        ->and($this->attempts)->toBe(3);
});

it('does not retry a failure that a retry cannot fix', function () {
    failLeadCreation(1, new RuntimeException('The disk is full.'));

    signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertServerError();

    expect(Lead::query()->count())->toBe(0)
        ->and($this->attempts)->toBe(1);
});
