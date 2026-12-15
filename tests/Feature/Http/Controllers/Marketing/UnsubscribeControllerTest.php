<?php

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\ConsentRecord;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\URL;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->organization->update(['name' => 'Acme Finance']);
    $lead = Lead::factory()->create();
    $campaign = Campaign::factory()->create();
    $this->message = MarketingMessage::query()->create([
        'workspace_id' => $campaign->workspace_id,
        'campaign_id' => $campaign->id,
        'contact_id' => $lead->contact_id,
        'lead_id' => $lead->id,
        'channel' => MessageChannel::Email,
        'purpose' => MessagePurpose::Marketing,
        'status' => MarketingMessageStatus::Sent,
        'sent_at' => now(),
    ]);
    ConsentRecord::factory()->create(['contact_id' => $lead->contact_id, 'purpose' => ConsentPurpose::Marketing, 'channel' => ConsentChannel::Any, 'status' => ConsentStatus::Granted, 'captured_at' => now()->subWeek()]);
    $this->link = URL::signedRoute('marketing.unsubscribe', ['message' => $this->message->id]);
    TenantContext::forget();
});

function marketingAnswers(MarketingMessage $message): array
{
    return ConsentRecord::query()->withoutGlobalScopes()
        ->where('contact_id', $message->contact_id)
        ->where('purpose', ConsentPurpose::Marketing)
        ->orderBy('id')
        ->get()
        ->map(fn (ConsentRecord $record): string => "{$record->channel->value}:{$record->status->value}")
        ->all();
}

it('asks before unsubscribing, as link scanners open links', function () {
    $this->get($this->link)
        ->assertOk()
        ->assertSee('Stop marketing messages by Email from Acme Finance?')
        ->assertSee('action="'.e($this->link).'"', false);

    expect(marketingAnswers($this->message))->toBe(['any:granted']);
});

it('withdraws marketing consent on the message\'s channel, once', function () {
    $this->post($this->link)->assertOk()->assertSee('You are unsubscribed');
    $this->post($this->link)->assertOk()->assertSee('You are unsubscribed');

    $record = ConsentRecord::query()->withoutGlobalScopes()->latest('id')->first();

    expect(marketingAnswers($this->message))->toBe(['any:granted', 'email:withdrawn'])
        ->and($record)
        ->organization_id->toBe($this->organization->id)
        ->source->toBe(ConsentSource::Unsubscribe)
        ->lead_id->toBe($this->message->lead_id)
        ->evidence->toBe(['marketing_message_id' => $this->message->id, 'campaign_id' => $this->message->campaign_id])
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'consent.unsubscribed')->count())->toBe(1);
});

it('accepts a mail client\'s one-click unsubscribe', function () {
    $this->post($this->link, ['List-Unsubscribe' => 'One-Click'])
        ->assertOk()
        ->assertContent('');

    expect(marketingAnswers($this->message))->toBe(['any:granted', 'email:withdrawn']);
});

it('refuses links that are not signed for that message', function (Closure $url) {
    $this->get($url($this))->assertForbidden();
    $this->post($url($this))->assertForbidden();

    expect(marketingAnswers($this->message))->toBe(['any:granted']);
})->with([
    'unsigned' => [fn ($test) => route('marketing.unsubscribe', ['message' => $test->message->id])],
    'another message' => [fn ($test) => str_replace('/unsubscribe/'.$test->message->id, '/unsubscribe/'.($test->message->id + 1), $test->link)],
    'tampered' => [fn ($test) => $test->link.'0'],
]);

it('finds the message in its own organization', function () {
    $other = Organization::factory()->create();
    TenantContext::set($other);

    $this->post($this->link)->assertOk();

    expect(ConsentRecord::query()->withoutGlobalScopes()->latest('id')->first()->organization_id)->toBe($this->organization->id);
});

it('answers not found for a signed link to a message that no longer exists', function () {
    $link = URL::signedRoute('marketing.unsubscribe', ['message' => 999999]);

    $this->get($link)->assertNotFound();
});
