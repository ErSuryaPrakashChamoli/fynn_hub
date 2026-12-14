<?php

use App\Enums\ApiClientKind;
use App\Models\Lead;
use App\Models\LeadSource;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $this->website = issueApiClient(ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website));

    $payload = jsonFixture('website/enquiry');
    signedRequest($this->website, 'POST', '/api/v1/website/leads', $payload)->assertCreated();
    $this->lead = Lead::query()->sole();
});

it('shows a lead\'s status by Central Lead ID without the customer\'s contact details', function () {
    $response = signedRequest($this->website, 'GET', '/api/v1/leads/'.$this->lead->central_lead_id);

    $response->assertOk()
        ->assertJsonPath('data.central_lead_id', $this->lead->central_lead_id)
        ->assertJsonPath('data.website_lead_id', 'fynnedge:enquiry:01JF4Q8Z3K7M2N5P6R8S9T0V1W')
        ->assertJsonPath('data.distribution.status', 'pending')
        ->assertJsonPath('data.history.0.label', 'Lead received from FynnEdge Website');

    expect($response->getContent())
        ->not->toContain('9876543210')
        ->not->toContain('asha.verma@example.com');
});

it('finds a lead by the website\'s own reference', function () {
    signedRequest($this->website, 'GET', '/api/v1/leads/lookup?external_id='.urlencode('fynnedge:enquiry:01JF4Q8Z3K7M2N5P6R8S9T0V1W'))
        ->assertOk()
        ->assertJsonPath('data.fynnhub_reference', $this->lead->reference);
});

it('hides leads from clients of other sources', function () {
    $partner = issueApiClient(ApiClientKind::Partner, LeadSource::findByCode('dsa'));

    signedRequest($partner, 'GET', '/api/v1/leads/'.$this->lead->central_lead_id)->assertNotFound();
});

it('pages through the changes feed with a cursor', function () {
    $first = signedRequest($this->website, 'GET', '/api/v1/leads/changes?after=0&limit=1');

    $first->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('has_more', true)
        ->assertJsonPath('data.0.lead.central_lead_id', $this->lead->central_lead_id);

    $rest = signedRequest($this->website, 'GET', '/api/v1/leads/changes?after='.$first->json('next_cursor').'&limit=100');

    $rest->assertOk()->assertJsonPath('has_more', false);
    expect($rest->json('data'))->not->toBeEmpty()
        ->and($rest->json('data.0.cursor'))->toBeGreaterThan($first->json('next_cursor'));
});

it('requires a valid signature on reads too', function () {
    signedRequest($this->website, 'GET', '/api/v1/leads/'.$this->lead->central_lead_id, headers: ['X-FynnEdge-Signature' => 'sha256=bad'])
        ->assertUnauthorized();
});
