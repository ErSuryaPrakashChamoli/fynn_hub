<?php

use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\LeadChannel;
use App\Enums\MetaConnectionStatus;
use App\Enums\OrganizationStatus;
use App\Models\Alert;
use App\Models\ConsentRecord;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\MetaLeadForm;
use App\Models\MetaPage;
use App\Models\SourceFieldMapping;
use App\Services\Intake\InboundReplayer;
use App\Services\Meta\MetaLeadFetcher;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret']);

    $this->page = MetaPage::factory()->create(['page_id' => '111']);
    $this->form = MetaLeadForm::factory()->for($this->page, 'page')->create(['form_id' => '222', 'name' => 'PL Diwali form']);
    $this->message = InboundMessage::query()->create([
        'channel' => InboundChannel::MetaLead,
        'external_id' => '9001',
        'method' => 'POST',
        'path' => 'api/webhooks/meta',
        'body' => json_encode(['leadgen_id' => '9001', 'page_id' => '111', 'form_id' => '222']),
        'status' => InboundStatus::Received,
        'received_at' => now(),
    ]);
});

it('fetches the full lead with appsecret_proof and creates an Instagram lead with its ad attribution', function () {
    SourceFieldMapping::query()->create([
        'lead_source_id' => LeadSource::findByCode(LeadSource::Instagram)->id,
        'meta_lead_form_id' => $this->form->id,
        'external_field' => 'monthly_net_salary',
        'target_field' => 'monthly_income',
    ]);

    Http::fake(['graph.facebook.com/*' => Http::response(jsonFixture('meta/graph_lead', ['LEADGEN_ID' => '9001', 'FORM_ID' => '222']))]);

    app(MetaLeadFetcher::class)->fetch($this->message);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v27.0/9001')
        && $request['appsecret_proof'] === hash_hmac('sha256', $this->page->page_access_token, 'meta-app-secret'));

    $lead = Lead::query()->sole();

    expect($lead)
        ->channel->toBe(LeadChannel::Instagram)
        ->meta_lead_id->toBe('9001')
        ->customer_name->toBe('Karan Mehta')
        ->and((float) $lead->requested_amount)->toBe(500000.0)
        ->and((float) $lead->monthly_income)->toBe(75000.0)
        ->and($lead->contact->mobile)->toBe('9876501234')
        ->and($lead->source->code)->toBe('instagram')
        ->and($lead->firstAttribution)
        ->campaign_name->toBe('Personal Loan - Diwali')
        ->ad_name->toBe('PL - Salaried - Video')
        ->form_name->toBe('PL Diwali form')
        ->and($this->message->fresh()->status)->toBe(InboundStatus::Processed);
});

it('records each custom disclaimer checkbox as consent given or refused', function () {
    $lead = jsonFixture('meta/graph_lead', ['LEADGEN_ID' => '9001', 'FORM_ID' => '222']);
    $lead['custom_disclaimer_responses'] = [
        ['checkbox_key' => 'call_consent', 'is_checked' => '1'],
        ['checkbox_key' => 'whatsapp_offers', 'is_checked' => ''],
    ];
    Http::fake(['graph.facebook.com/*' => Http::response($lead)]);

    app(MetaLeadFetcher::class)->fetch($this->message);

    expect(ConsentRecord::query()->orderBy('id')->get()->map(fn (ConsentRecord $record): array => [$record->status, $record->source, $record->evidence['checkbox_key']])->all())
        ->toBe([
            [ConsentStatus::Granted, ConsentSource::MetaLeadForm, 'call_consent'],
            [ConsentStatus::Denied, ConsentSource::MetaLeadForm, 'whatsapp_offers'],
        ]);
});

it('rejects leads for Pages FynnHub does not manage and raises an alert', function () {
    $this->message->forceFill(['body' => json_encode(['leadgen_id' => '9001', 'page_id' => '999'])])->save();

    app(MetaLeadFetcher::class)->fetch($this->message);

    expect($this->message->fresh()->status)->toBe(InboundStatus::Rejected)
        ->and(Alert::query()->withoutGlobalScopes()->whereNull('organization_id')->where('key', 'meta.page_not_connected')->exists())->toBeTrue()
        ->and(Alert::query()->where('key', 'meta.page_not_connected')->exists())->toBeFalse();
});

it('takes no leads in while the organization is suspended, and lets them be replayed afterwards', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(jsonFixture('meta/graph_lead', ['LEADGEN_ID' => '9001', 'FORM_ID' => '222']))]);
    $this->organization->update(['status' => OrganizationStatus::Suspended]);

    app(MetaLeadFetcher::class)->fetch($this->message);

    Http::assertNothingSent();
    expect($this->message->fresh())
        ->status->toBe(InboundStatus::Rejected)
        ->status_reason->toContain('suspended')
        ->and(app(InboundReplayer::class)->canReplay($this->message->fresh()))->toBeTrue();

    $this->organization->update(['status' => OrganizationStatus::Active]);
    app(MetaLeadFetcher::class)->fetch($this->message->fresh());

    expect(Lead::query()->sole()->meta_lead_id)->toBe('9001');
});

it('marks the connection invalid and keeps the lead retryable when the token has expired', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Session has expired', 'code' => 190]], 400)]);

    expect(fn () => app(MetaLeadFetcher::class)->fetch($this->message))->toThrow(RuntimeException::class);

    expect($this->page->connection->fresh()->status)->toBe(MetaConnectionStatus::Invalid)
        ->and(Alert::query()->where('key', 'meta.token_invalid')->sole()->severity->value)->toBe('critical')
        ->and(Lead::query()->count())->toBe(0);
});
