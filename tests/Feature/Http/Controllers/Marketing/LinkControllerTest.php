<?php

use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MarketingClick;
use App\Models\MarketingMessage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\URL;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $lead = Lead::factory()->create();
    $campaign = Campaign::factory()->create(['workspace_id' => $lead->workspace_id]);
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
    $this->address = 'https://fynnedge.example/rates?city=Pune&term=20';
    $this->link = URL::signedRoute('marketing.link', ['message' => $this->message->id, 'url' => $this->address]);
    TenantContext::forget();
});

/**
 * @return list<array{organization_id: int, workspace_id: int, url: string}>
 */
function recordedClicks(): array
{
    return MarketingClick::query()->withoutGlobalScopes()->orderBy('id')->get(['organization_id', 'workspace_id', 'url'])->toArray();
}

it('sends the person on to the link and records each click, keeping the first click\'s time', function () {
    $this->travelTo('2026-12-16 10:00:00');
    $this->get($this->link)->assertRedirect($this->address);
    $this->travelTo('2026-12-16 11:30:00');
    $this->get($this->link)->assertRedirect($this->address);

    $click = ['organization_id' => $this->organization->id, 'workspace_id' => $this->message->workspace_id, 'url' => $this->address];

    expect(recordedClicks())->toBe([$click, $click])
        ->and($this->message->fresh()->first_clicked_at->toDateTimeString())->toBe('2026-12-16 10:00:00');
});

it('refuses a link whose address, message or signature was changed, and records nothing', function (string $change) {
    $link = match ($change) {
        'address' => str_replace(urlencode('fynnedge.example'), urlencode('attacker.example'), $this->link),
        'message' => str_replace('/links/'.$this->message->id.'?', '/links/'.($this->message->id + 1).'?', $this->link),
        'signature' => preg_replace('/&signature=[^&]+/', '', $this->link),
    };

    expect($link)->not->toBe($this->link);

    $this->get($link)->assertForbidden();

    expect(recordedClicks())->toBe([])
        ->and($this->message->fresh()->first_clicked_at)->toBeNull();
})->with(['address', 'message', 'signature']);

it('does not count a link checker\'s HEAD request as a click', function () {
    $this->call('HEAD', $this->link)->assertRedirect($this->address);

    expect(recordedClicks())->toBe([]);
});

it('never redirects to anything but a web address, even when signed', function () {
    $link = URL::signedRoute('marketing.link', ['message' => $this->message->id, 'url' => 'javascript:alert(1)']);

    $this->get($link)->assertNotFound();

    expect(recordedClicks())->toBe([]);
});
