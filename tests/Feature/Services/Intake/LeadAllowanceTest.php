<?php

use App\Enums\ApiClientKind;
use App\Enums\Plan;
use App\Models\Alert;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Services\Platform\UsageMeter;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $source = LeadSource::findByCode('dsa');
    $source->update(['is_active' => true]);
    $this->partner = issueApiClient(ApiClientKind::Partner, $source);
});

it('counts every new lead against the organization\'s monthly usage', function () {
    signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertCreated();
    signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertOk();

    expect(app(UsageMeter::class)->current(UsageMeter::Leads, $this->organization->id))->toBe(1)
        ->and(Alert::query()->where('key', 'like', 'plan.lead_allowance_exceeded:%')->exists())->toBeFalse();
});

it('still accepts leads beyond the plan allowance and raises an alert instead', function () {
    $this->organization->update(['plan' => Plan::Trial]);
    app(UsageMeter::class)->increment(UsageMeter::Leads, 500, $this->organization->id);

    signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertCreated();

    expect(Lead::query()->count())->toBe(1)
        ->and(Alert::query()->where('key', 'plan.lead_allowance_exceeded:'.now()->format('Y-m'))->sole()->organization_id)->toBe($this->organization->id);
});
