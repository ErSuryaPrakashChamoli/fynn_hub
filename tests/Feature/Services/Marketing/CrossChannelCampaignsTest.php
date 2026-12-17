<?php

use App\Enums\MarketingChannelKind;
use App\Enums\Plan;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Marketing\CrossChannelCampaigns;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->admin()->create();
    $this->workspace = Workspace::factory()->create();
    $this->account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme Meta']);

    foreach (['130001' => 'Ad A', '130002' => 'Ad B'] as $adId => $adName) {
        AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'campaign_id' => '120001', 'campaign_name' => 'Home loan leads', 'adset_key' => '125001', 'adset_name' => 'Salaried', 'ad_key' => $adId, 'ad_name' => $adName]);
    }

    $this->campaign = MarketingCampaign::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Diwali home loans']);
    $this->other = MarketingCampaign::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Always on']);
    $this->service = app(CrossChannelCampaigns::class);
});

/**
 * Link an ad campaign, ad set or ad of the test account by its keys.
 */
function linkAd(MarketingCampaign $campaign, MarketingChannelKind $kind, string $adsetKey = '', string $adKey = '', mixed $budget = null, string $campaignKey = '120001'): mixed
{
    return test()->service->link($campaign, $kind, ['ad' => json_encode([test()->account->id, $campaignKey, $adsetKey, $adKey]), 'budget' => $budget], test()->user);
}

function refusal(Closure $link): string
{
    try {
        $link();
    } catch (ValidationException $exception) {
        return collect($exception->errors())->flatten()->first();
    }

    throw new RuntimeException('The link was not refused.');
}

it('offers the ad sets of the client\'s stored spend and links one with its names and budget', function () {
    $option = json_encode([$this->account->id, '120001', '125001', '']);

    expect($this->service->adOptions($this->workspace->id, MarketingChannelKind::AdSet))->toBe([$option => 'Acme Meta · Home loan leads › Salaried'])
        ->and($this->service->adOptions(Workspace::factory()->create()->id, MarketingChannelKind::AdSet))->toBe([]);

    $channel = linkAd($this->campaign, MarketingChannelKind::AdSet, '125001', budget: '20000');

    expect($channel->fresh())->kind->toBe(MarketingChannelKind::AdSet)
        ->and($channel->fresh()->only(['label', 'ad_account_id', 'campaign_key', 'adset_key', 'ad_key', 'budget']))->toBe(['label' => 'Home loan leads › Salaried', 'ad_account_id' => $this->account->id, 'campaign_key' => '120001', 'adset_key' => '125001', 'ad_key' => '', 'budget' => '20000.00'])
        ->and(AuditLog::query()->where('action', 'marketing_campaign.channel_linked')->sole()->user_id)->toBe($this->user->id);
});

it('refuses an ad part whose spend another part already counts', function (MarketingChannelKind $first, array $firstKeys, bool $sameCampaign, MarketingChannelKind $second, array $secondKeys, string $message) {
    linkAd($this->campaign, $first, ...$firstKeys);

    expect(refusal(fn () => linkAd($sameCampaign ? $this->campaign : $this->other, $second, ...$secondKeys)))->toContain($message);
})->with([
    'an ad set of a linked campaign, in another campaign' => [MarketingChannelKind::AdCampaign, [], false, MarketingChannelKind::AdSet, ['125001'], 'It overlaps the ad campaign "Home loan leads" in "Diwali home loans"'],
    'the ad set of a linked ad' => [MarketingChannelKind::Ad, ['125001', '130001'], true, MarketingChannelKind::AdSet, ['125001'], 'It overlaps the ad "Home loan leads › Salaried › Ad A"'],
    'the campaign of a linked ad' => [MarketingChannelKind::Ad, ['125001', '130001'], false, MarketingChannelKind::AdCampaign, [], 'counted twice'],
    'the same ad set again' => [MarketingChannelKind::AdSet, ['125001'], false, MarketingChannelKind::AdSet, ['125001'], '"Home loan leads › Salaried" is already part of "Diwali home loans".'],
]);

it('links ads side by side', function () {
    linkAd($this->campaign, MarketingChannelKind::Ad, '125001', '130001');
    linkAd($this->other, MarketingChannelKind::Ad, '125001', '130002');

    expect($this->campaign->channels()->count() + $this->other->channels()->count())->toBe(2);
});

it('refuses parts of another client or without stored spend', function () {
    $elsewhere = Workspace::factory()->create();
    $foreignAccount = AdAccount::factory()->create(['workspace_id' => $elsewhere->id]);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $foreignAccount->id, 'campaign_id' => '990001']);
    $foreignMessages = Campaign::factory()->create(['workspace_id' => $elsewhere->id]);

    expect(refusal(fn () => $this->service->link($this->campaign, MarketingChannelKind::AdCampaign, ['ad' => json_encode([$foreignAccount->id, '990001', '', ''])], $this->user)))->toBe('Choose the ad campaign from an ad account of this client.')
        ->and(refusal(fn () => linkAd($this->campaign, MarketingChannelKind::AdSet, '125999')))->toBe('No spend is stored for this ad set. Import or read its spend first.')
        ->and(refusal(fn () => $this->service->link($this->campaign, MarketingChannelKind::Ad, ['ad' => 'not keys'], $this->user)))->toBe('Choose the ad.')
        ->and(refusal(fn () => $this->service->link($this->campaign, MarketingChannelKind::MessageCampaign, ['campaign_id' => $foreignMessages->id], $this->user)))->toBe('Choose one of this client\'s.')
        ->and($this->campaign->channels()->count())->toBe(0);
});

it('keeps a UTM value, whatever its case, in one campaign of a client', function () {
    $channel = $this->service->link($this->campaign, MarketingChannelKind::Utm, ['utm_campaign' => ' Diwali-Offer '], $this->user);

    expect($channel)->utm_campaign->toBe('diwali-offer')->label->toBe('diwali-offer')
        ->and(refusal(fn () => $this->service->link($this->other, MarketingChannelKind::Utm, ['utm_campaign' => 'DIWALI-OFFER'], $this->user)))->toBe('"diwali-offer" is already part of "Diwali home loans".');

    $elsewhere = MarketingCampaign::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);

    expect($this->service->link($elsewhere, MarketingChannelKind::Utm, ['utm_campaign' => 'diwali-offer'], $this->user)->exists)->toBeTrue();
});

it('gives only ad parts a budget, of 0 or more', function () {
    expect(refusal(fn () => $this->service->link($this->campaign, MarketingChannelKind::Utm, ['utm_campaign' => 'diwali', 'budget' => '5000'], $this->user)))->toBe('Only ad campaigns, ad sets and ads have a budget of their own.')
        ->and(refusal(fn () => linkAd($this->campaign, MarketingChannelKind::AdCampaign, budget: '-1')))->toBe('The budget must be an amount of 0 or more.');

    $channel = linkAd($this->campaign, MarketingChannelKind::AdCampaign);
    $this->service->setBudget($channel, '15000.5', $this->user);
    $utm = $this->service->link($this->campaign, MarketingChannelKind::Utm, ['utm_campaign' => 'diwali'], $this->user);

    expect($channel->fresh()->budget)->toBe('15000.50')
        ->and(refusal(fn () => $this->service->setBudget($utm, '10', $this->user)))->toBe('Only ad campaigns, ad sets and ads have a budget of their own.')
        ->and(refusal(fn () => $this->service->setBudget($channel, 'lots', $this->user)))->toBe('The budget must be an amount of 0 or more.');
});

it('refuses parts the plan does not include', function () {
    $this->organization->update(['plan' => Plan::Business]);
    $item = ContentItem::factory()->create(['workspace_id' => $this->workspace->id]);

    expect(refusal(fn () => $this->service->link($this->campaign, MarketingChannelKind::Content, ['content_item_id' => $item->id], $this->user)))->toBe('Your plan does not include content studio and asset library.');
});

it('takes a part out with an audit entry', function () {
    $channel = $this->service->link($this->campaign, MarketingChannelKind::Utm, ['utm_campaign' => 'diwali'], $this->user);

    $this->service->unlink($channel, $this->user);

    expect($this->campaign->channels()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'marketing_campaign.channel_unlinked')->sole()->description)->toBe('UTM campaign "diwali" taken out of "Diwali home loans"');
});
