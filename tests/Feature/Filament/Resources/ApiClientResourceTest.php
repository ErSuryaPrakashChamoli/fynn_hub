<?php

use App\Enums\ApiClientKind;
use App\Enums\LeadChannel;
use App\Enums\UserRole;
use App\Filament\Resources\ApiClients\Pages\ListApiClients;
use App\Filament\Resources\ApiClients\Pages\ViewApiClient;
use App\Models\ApiClient;
use App\Models\AuditLog;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->role(UserRole::IntegrationAdmin)->create();
    $this->actingAs($this->user);
});

it('issues a client and shows its key and secret once', function () {
    $source = LeadSource::factory()->website()->create();

    $page = Livewire::test(ListApiClients::class)
        ->callAction('issue', data: [
            'name' => 'FynnEdge website (production)',
            'kind' => ApiClientKind::Website->value,
            'lead_source_id' => $source->id,
            'require_signature' => true,
            'allowed_ips' => ['203.0.113.10', '198.51.100.0/24'],
        ])
        ->assertHasNoActionErrors()
        ->assertActionMounted('issuedCredentials');

    $client = ApiClient::query()->sole();

    expect($client->name)->toBe('FynnEdge website (production)')
        ->and($client->allowed_ips)->toBe(['203.0.113.10', '198.51.100.0/24'])
        ->and($client->created_by)->toBe($this->user->id)
        ->and($client->key_hash)->toHaveLength(64);

    $page->assertMountedActionModalSee($client->key_prefix)
        ->assertMountedActionModalSee('They will not be shown again.');
});

it('rejects an invalid IP range', function () {
    Livewire::test(ListApiClients::class)
        ->callAction('issue', data: [
            'name' => 'Partner',
            'kind' => ApiClientKind::Lms->value,
            'allowed_ips' => ['not-an-ip'],
        ])
        ->assertHasActionErrors(['allowed_ips.0']);

    expect(ApiClient::query()->exists())->toBeFalse();
});

it('requires a lead source for a partner client', function () {
    Livewire::test(ListApiClients::class)
        ->callAction('issue', data: [
            'name' => 'DSA partner',
            'kind' => ApiClientKind::Partner->value,
        ])
        ->assertHasActionErrors(['lead_source_id' => 'required']);
});

it('issues a Google Ads client with a key and the webhook URL, and no signing secret', function () {
    $source = LeadSource::factory()->create(['channel' => LeadChannel::GoogleAds]);

    $page = Livewire::test(ListApiClients::class)
        ->callAction('issue', data: [
            'name' => 'Google Ads lead forms',
            'kind' => ApiClientKind::GoogleAds->value,
            'lead_source_id' => $source->id,
        ])
        ->assertHasNoActionErrors()
        ->assertActionMounted('issuedCredentials');

    $client = ApiClient::query()->sole();

    expect($client->kind)->toBe(ApiClientKind::GoogleAds)
        ->and($client->require_signature)->toBeFalse()
        ->and($client->secrets()->count())->toBe(0);

    $page->assertMountedActionModalSee(route('webhooks.google-ads.receive'))
        ->assertMountedActionModalSee($client->key_prefix)
        ->assertMountedActionModalDontSee('Signing secret');

    Livewire::test(ViewApiClient::class, ['record' => $client->getRouteKey()])
        ->assertActionHidden('rotateSecret')
        ->assertActionVisible('rotateKey');
});

it('requires a lead source for a Google Ads client', function () {
    Livewire::test(ListApiClients::class)
        ->callAction('issue', data: [
            'name' => 'Google Ads lead forms',
            'kind' => ApiClientKind::GoogleAds->value,
        ])
        ->assertHasActionErrors(['lead_source_id' => 'required']);
});

it('rotates the signing secret, keeping the previous one for the grace period', function () {
    $credentials = issueApiClient(ApiClientKind::Lms);
    $client = $credentials->client;

    Livewire::test(ViewApiClient::class, ['record' => $client->getRouteKey()])
        ->callAction('rotateSecret')
        ->assertActionMounted('issuedCredentials');

    $secrets = $client->secrets()->reorder('id')->get();

    expect($secrets)->toHaveCount(2)
        ->and($secrets[0]->expires_at->isFuture())->toBeTrue()
        ->and($secrets[1]->expires_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'api_client.secret_rotated')->value('user_id'))->toBe($this->user->id);
});

it('revokes a client so its key stops working', function () {
    $credentials = issueApiClient(ApiClientKind::Website, LeadSource::factory()->website()->create(), requireSignature: false);

    Livewire::test(ViewApiClient::class, ['record' => $credentials->client->getRouteKey()])
        ->callAction('revoke');

    expect($credentials->client->refresh()->isUsable())->toBeFalse();

    $this->withToken($credentials->plainKey)
        ->getJson('/api/v1/ping')
        ->assertUnauthorized();
});

it('is not available to operations staff', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());

    $this->get(route('filament.admin.resources.api-clients.index'))->assertForbidden();
});

it('issues the key of a client\'s own LMS, limited to that client', function () {
    $client = Workspace::factory()->create(['name' => 'Acme']);

    Livewire::test(ListApiClients::class)
        ->callAction('issue', data: ['name' => 'Acme LMS', 'kind' => ApiClientKind::Lms->value, 'workspace_id' => $client->id])
        ->assertHasNoActionErrors();

    $key = ApiClient::query()->sole();

    expect($key->workspace_id)->toBe($client->id);

    Livewire::test(ListApiClients::class)->assertTableColumnStateSet('workspace.name', 'Acme', $key);
});

it('limits only an LMS key to a client, and only to one of this organization', function () {
    $client = Workspace::factory()->create();
    $foreign = inAnotherOrganization(fn (): Workspace => Workspace::factory()->create());

    Livewire::test(ListApiClients::class)
        ->callAction('issue', data: ['name' => 'Foreign', 'kind' => ApiClientKind::Lms->value, 'workspace_id' => $foreign->id])
        ->assertHasActionErrors(['workspace_id']);

    Livewire::test(ListApiClients::class)
        ->callAction('issue', data: ['name' => 'Website', 'kind' => ApiClientKind::Website->value, 'workspace_id' => $client->id])
        ->assertHasNoActionErrors();

    expect($foreign->organization_id)->not->toBe($this->organization->id)
        ->and(ApiClient::query()->sole()->workspace_id)->toBeNull();
});
