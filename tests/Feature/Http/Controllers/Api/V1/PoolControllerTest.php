<?php

use App\Enums\ApiClientKind;
use App\Enums\DecisionOutcome;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Organization;
use App\Models\Workspace;
use App\Services\Distribution\DistributionEngine;
use App\Services\Security\IssuedCredentials;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

/**
 * A lead published to the open pool of the current organization.
 */
function openPoolLead(int $claimWindowMinutes = 15): Lead
{
    if (! DistributionPolicy::query()->exists()) {
        DistributionPolicy::factory()->openPool($claimWindowMinutes)->create();
    }

    $lead = Lead::factory()->create();
    app(DistributionEngine::class)->route($lead);

    return $lead;
}

it('lists the open pool leads of the client\'s organization, oldest first', function () {
    $lms = issueApiClient(ApiClientKind::Lms);
    $older = openPoolLead();
    $this->travel(1)->minutes();
    $newer = openPoolLead();
    TenantContext::run(Organization::factory()->create(), fn (): Lead => openPoolLead());

    signedRequest($lms, 'GET', '/api/v1/pool')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.central_lead_id', $older->central_lead_id)
        ->assertJsonPath('data.0.pool', 'open')
        ->assertJsonPath('data.1.central_lead_id', $newer->central_lead_id);
});

it('leaves leads whose claim window ended out of the list', function () {
    $lms = issueApiClient(ApiClientKind::Lms);
    openPoolLead(claimWindowMinutes: 5);

    $this->travel(5)->minutes();

    signedRequest($lms, 'GET', '/api/v1/pool')->assertOk()->assertJsonCount(0, 'data');
});

it('gives the lead to the claimer who wins', function () {
    $lead = openPoolLead();

    signedRequest(issueApiClient(ApiClientKind::Lms), 'POST', '/api/v1/pool/claims', ['central_lead_id' => $lead->central_lead_id, 'lms_employee_id' => 'E-7', 'name' => 'Isha'])
        ->assertOk()
        ->assertJson(['success' => true, 'claimed' => true, 'message' => 'Claimed. Waiting for the LMS to confirm the assignment.']);

    expect($lead->distributionDecisions()->sole())
        ->outcome->toBe(DecisionOutcome::Claimed)
        ->requested_lms_employee_id->toBe('E-7')
        ->requested_employee_name->toBe('Isha');
});

it('tells a later claimer that someone else was first', function () {
    $lms = issueApiClient(ApiClientKind::Lms);
    $lead = openPoolLead();
    signedRequest($lms, 'POST', '/api/v1/pool/claims', ['central_lead_id' => $lead->central_lead_id, 'lms_employee_id' => 'E-7'])->assertOk();

    signedRequest($lms, 'POST', '/api/v1/pool/claims', ['central_lead_id' => $lead->central_lead_id, 'lms_employee_id' => 'E-8'])
        ->assertConflict()
        ->assertJson(['claimed' => false, 'reason_code' => 'already_claimed', 'message' => 'Someone else claimed the lead first.']);
});

it('does not reveal another organization\'s pool lead', function () {
    $foreignLead = TenantContext::run(Organization::factory()->create(), fn (): Lead => openPoolLead());

    signedRequest(issueApiClient(ApiClientKind::Lms), 'POST', '/api/v1/pool/claims', ['central_lead_id' => $foreignLead->central_lead_id, 'lms_employee_id' => 'E-7'])
        ->assertNotFound()
        ->assertJson(['reason_code' => 'not_found']);

    expect(TenantContext::run($foreignLead->organization_id, fn () => $foreignLead->distributionDecisions()->sole()->outcome))->toBe(DecisionOutcome::Pooled);
});

it('refuses the pool to clients that are not the LMS', function () {
    $website = issueApiClient(ApiClientKind::Website, LeadSource::factory()->website()->create());

    signedRequest($website, 'POST', '/api/v1/pool/claims', ['central_lead_id' => str_repeat('A', 26), 'lms_employee_id' => 'E-7'])
        ->assertForbidden()
        ->assertJson(['message' => 'This API key may not use this endpoint.']);
});

it('refuses a claim without an API key', function () {
    $this->postJson('/api/v1/pool/claims', [])->assertUnauthorized();
});

it('requires the lead and the employee', function () {
    signedRequest(issueApiClient(ApiClientKind::Lms), 'POST', '/api/v1/pool/claims', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['central_lead_id', 'lms_employee_id']);
});

it('shows and gives each LMS only the pool leads that belong with it', function () {
    $acme = Workspace::factory()->create();
    connectLms();
    connectLms(attributes: ['workspace_id' => $acme->id]);
    $agencyKey = issueApiClient(ApiClientKind::Lms);
    $acmeKey = issueApiClient(ApiClientKind::Lms, workspace: $acme);
    $agencyLead = openPoolLead();
    $acmeLead = Lead::factory()->create(['workspace_id' => $acme->id]);
    app(DistributionEngine::class)->route($acmeLead);
    $claim = fn (IssuedCredentials $key, Lead $lead) => signedRequest($key, 'POST', '/api/v1/pool/claims', ['central_lead_id' => $lead->central_lead_id, 'lms_employee_id' => '7']);

    signedRequest($agencyKey, 'GET', '/api/v1/pool')->assertJsonCount(1, 'data')->assertJsonPath('data.0.central_lead_id', $agencyLead->central_lead_id);
    signedRequest($acmeKey, 'GET', '/api/v1/pool')->assertJsonCount(1, 'data')->assertJsonPath('data.0.central_lead_id', $acmeLead->central_lead_id);

    $claim($agencyKey, $acmeLead)->assertNotFound();
    $claim($acmeKey, $agencyLead)->assertNotFound();
    $claim($acmeKey, $acmeLead)->assertOk();
});

it('shows a key limited to a client without its own LMS that client\'s pool leads only', function () {
    $client = Workspace::factory()->create();
    $key = issueApiClient(ApiClientKind::Lms, workspace: $client);
    openPoolLead();
    $lead = Lead::factory()->create(['workspace_id' => $client->id]);
    app(DistributionEngine::class)->route($lead);

    signedRequest($key, 'GET', '/api/v1/pool')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.central_lead_id', $lead->central_lead_id);
});
