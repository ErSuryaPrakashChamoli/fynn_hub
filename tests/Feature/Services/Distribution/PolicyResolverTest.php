<?php

use App\Enums\MarketingChannelKind;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadSubmission;
use App\Models\MarketingCampaign;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Distribution\PolicyResolver;
use App\Services\Marketing\CrossChannelCampaigns;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('applies the matching active policy with the lowest priority number', function () {
    $lead = Lead::factory()->create();
    DistributionPolicy::factory()->fcfs()->create(['priority' => 1, 'is_active' => false]);
    DistributionPolicy::factory()->weighted()->create(['priority' => 20]);
    $chosen = DistributionPolicy::factory()->openPool()->create(['priority' => 10]);
    DistributionPolicy::factory()->fcfs()->withConditions(['source_codes' => ['someone-else']])->create(['priority' => 5]);

    expect(app(PolicyResolver::class)->resolve($lead)?->distribution_policy_id)->toBe($chosen->getKey());
});

it('returns no policy when none matches', function () {
    $lead = Lead::factory()->create();
    DistributionPolicy::factory()->fcfs()->withConditions(['source_codes' => ['someone-else']])->create();

    expect(app(PolicyResolver::class)->resolve($lead))->toBeNull();
});

it('matches a lead by its source, product and workspace', function () {
    $source = LeadSource::factory()->create();
    $lead = Lead::factory()->for($source, 'source')->create();
    $policy = DistributionPolicy::factory()->fcfs()->withConditions([
        'source_codes' => [$source->code],
        'workspace_ids' => [$lead->workspace_id],
    ])->create();

    expect(app(PolicyResolver::class)->resolve($lead)?->distribution_policy_id)->toBe($policy->getKey());
});

it('applies a policy only in its weekly window', function (string $localTime, bool $applies) {
    $this->organization->update(['timezone' => 'Asia/Kolkata']);
    $policy = DistributionPolicy::factory()->fcfs()->withConditions(['schedule' => ['days' => [1], 'from' => '20:00', 'to' => '09:30']])->create();

    $version = app(PolicyResolver::class)->resolve(Lead::factory()->create(), CarbonImmutable::parse($localTime, 'Asia/Kolkata'));

    expect($version?->distribution_policy_id)->toBe($applies ? $policy->id : null);
})->with([
    'in the window' => ['2026-12-14 21:15', true],
    'outside it' => ['2026-12-15 21:00', false],
]);

it('places a moment in a weekly window in the organization\'s timezone', function (string $localTime, bool $inWindow) {
    $this->organization->update(['timezone' => 'Asia/Kolkata']);

    $schedule = ['days' => [1], 'from' => '20:00', 'to' => '09:30'];
    $at = CarbonImmutable::parse($localTime, 'Asia/Kolkata')->utc();

    expect(app(PolicyResolver::class)->inSchedule($schedule, $at))->toBe($inWindow);
})->with([
    'Monday evening, after the start' => ['2026-12-14 21:15', true],
    'Monday evening, before the start' => ['2026-12-14 19:59', false],
    'Tuesday early morning, the night that began Monday' => ['2026-12-15 03:00', true],
    'Tuesday at the end time' => ['2026-12-15 09:30', false],
    'Monday early morning, the night that began Sunday' => ['2026-12-14 03:00', false],
    'Tuesday evening, a day outside the window' => ['2026-12-15 21:00', false],
]);

it('applies a policy all day or never on the organization\'s holidays, as configured', function (string $rule, bool $inWindow) {
    $this->organization->update(['timezone' => 'Asia/Kolkata', 'settings' => ['holidays' => ['2026-12-25']]]);

    $schedule = ['days' => [1, 2, 3, 4, 5], 'from' => '09:30', 'to' => '20:00', 'holidays' => $rule];
    $christmasNoon = CarbonImmutable::parse('2026-12-25 12:00', 'Asia/Kolkata');

    expect(app(PolicyResolver::class)->inSchedule($schedule, $christmasNoon))->toBe($inWindow);
})->with([
    'applies all day' => ['include', true],
    'does not apply' => ['exclude', false],
]);

it('follows the organization\'s working hours, holidays being outside them', function (string $localTime, bool $worked) {
    $this->organization->update(['timezone' => 'Asia/Kolkata', 'settings' => ['holidays' => ['2026-12-25'], 'working_hours' => ['days' => [1, 2, 3, 4, 5, 6], 'from' => '09:30', 'to' => '18:30']]]);
    $at = CarbonImmutable::parse($localTime, 'Asia/Kolkata')->utc();

    expect(app(PolicyResolver::class)->inSchedule(['hours' => 'during'], $at))->toBe($worked)
        ->and(app(PolicyResolver::class)->inSchedule(['hours' => 'outside'], $at))->toBe(! $worked);
})->with([
    'Friday noon' => ['2026-12-18 12:00', true],
    'Friday at closing time' => ['2026-12-18 18:30', false],
    'Sunday noon' => ['2026-12-20 12:00', false],
    'noon on a Friday holiday' => ['2026-12-25 12:00', false],
]);

it('matches no lead by working hours while the organization has set none', function (string $hours) {
    expect(app(PolicyResolver::class)->inSchedule(['hours' => $hours], now()))->toBeFalse()
        ->and(app(PolicyResolver::class)->conditionsOverlap(['schedule' => ['hours' => $hours]], []))->toBeFalse();
})->with(['during', 'outside']);

it('tells whether policies following the working hours can take the same leads', function (array $first, array $second, bool $overlap) {
    $this->organization->update(['settings' => ['working_hours' => ['days' => [1, 2, 3, 4, 5, 6], 'from' => '09:30', 'to' => '18:30']]]);
    $resolver = app(PolicyResolver::class);

    expect($resolver->conditionsOverlap(['schedule' => $first], ['schedule' => $second]))->toBe($overlap)
        ->and($resolver->conditionsOverlap(['schedule' => $second], ['schedule' => $first]))->toBe($overlap);
})->with([
    'during and outside' => [['hours' => 'during'], ['hours' => 'outside'], false],
    'both outside' => [['hours' => 'outside'], ['hours' => 'outside'], true],
    'during, and a window inside it' => [['hours' => 'during'], ['days' => [6], 'from' => '18:00', 'to' => '20:00'], true],
    'during, and a window after it' => [['hours' => 'during'], ['days' => [6], 'from' => '18:30', 'to' => '20:00'], false],
    'outside, and Sunday daytime' => [['hours' => 'outside'], ['days' => [7], 'from' => '10:00', 'to' => '12:00', 'holidays' => 'exclude'], true],
    'outside, and Monday before opening' => [['hours' => 'outside'], ['days' => [1], 'from' => '08:00', 'to' => '09:00', 'holidays' => 'exclude'], true],
    'outside, and a window within working hours that skips holidays' => [['hours' => 'outside'], ['days' => [1], 'from' => '10:00', 'to' => '12:00', 'holidays' => 'exclude'], false],
    'outside, and a window within working hours that may fall on a holiday' => [['hours' => 'outside'], ['days' => [1], 'from' => '10:00', 'to' => '12:00'], true],
    'during, and one applying all day on holidays' => [['hours' => 'during'], ['days' => [7], 'holidays' => 'include'], false],
]);

it('covers the whole rest of the week when working hours run past midnight', function (array $window, bool $overlap) {
    $this->organization->update(['settings' => ['working_hours' => ['days' => [1, 7], 'from' => '22:00', 'to' => '06:00']]]);

    expect(app(PolicyResolver::class)->conditionsOverlap(['schedule' => ['hours' => 'outside']], ['schedule' => [...$window, 'holidays' => 'exclude']]))->toBe($overlap);
})->with([
    'Monday before six, worked since Sunday night' => [['days' => [1], 'from' => '02:00', 'to' => '06:00'], false],
    'Monday morning after it' => [['days' => [1], 'from' => '06:00', 'to' => '07:00'], true],
    'Tuesday before six, worked since Monday night' => [['days' => [2], 'from' => '02:00', 'to' => '06:00'], false],
    'Sunday evening before it' => [['days' => [7], 'from' => '21:00', 'to' => '22:00'], true],
    'Sunday late evening' => [['days' => [7], 'from' => '22:00', 'to' => '23:59'], false],
]);

it('tells whether one lead can meet two sets of conditions', function (array $first, array $second, bool $overlap) {
    $resolver = app(PolicyResolver::class);

    expect($resolver->conditionsOverlap($first, $second))->toBe($overlap)
        ->and($resolver->conditionsOverlap($second, $first))->toBe($overlap);
})->with([
    'both open' => [[], [], true],
    'a shared source' => [['source_codes' => ['website', 'meta']], ['source_codes' => ['meta']], true],
    'different sources' => [['source_codes' => ['website']], ['source_codes' => ['meta']], false],
    'one open to every source' => [['source_codes' => ['website']], [], true],
    'different products' => [['product_ids' => [1]], ['product_ids' => [2]], false],
    'different workspaces' => [['workspace_ids' => [1]], ['workspace_ids' => [2]], false],
    'office hours and the night after them' => [
        ['schedule' => ['days' => [1, 2, 3, 4, 5], 'from' => '09:30', 'to' => '20:00']],
        ['schedule' => ['days' => [1, 2, 3, 4, 5], 'from' => '20:00', 'to' => '09:30']],
        false,
    ],
    'weekdays and weekends' => [['schedule' => ['days' => [1, 2, 3, 4, 5]]], ['schedule' => ['days' => [6, 7]]], false],
    'a Sunday night running into Monday morning' => [
        ['schedule' => ['days' => [7], 'from' => '22:00', 'to' => '06:00']],
        ['schedule' => ['days' => [1], 'from' => '05:00', 'to' => '07:00']],
        true,
    ],
    'one applying all day on holidays' => [
        ['schedule' => ['days' => [1, 2, 3, 4, 5], 'from' => '09:30', 'to' => '20:00', 'holidays' => 'include']],
        ['schedule' => ['days' => [6, 7]]],
        true,
    ],
    'one never applying on holidays' => [
        ['schedule' => ['days' => [1, 2, 3, 4, 5], 'from' => '09:30', 'to' => '20:00', 'holidays' => 'exclude']],
        ['schedule' => ['days' => [6, 7], 'holidays' => 'include']],
        false,
    ],
]);

it('finds the organization\'s active policies of the same priority that can take the same leads', function () {
    $policy = DistributionPolicy::factory()->withConditions(['source_codes' => ['website']])->create(['priority' => 10]);
    $rival = DistributionPolicy::factory()->openPool()->create(['priority' => 10]);
    DistributionPolicy::factory()->create(['priority' => 20]);
    $switchedOff = DistributionPolicy::factory()->inactive()->create(['priority' => 10]);
    DistributionPolicy::factory()->withConditions(['source_codes' => ['meta']])->create(['priority' => 10]);
    TenantContext::run(Organization::factory()->create(), fn (): DistributionPolicy => DistributionPolicy::factory()->create(['priority' => 10]));

    expect(app(PolicyResolver::class)->overlapping($policy)->modelKeys())->toBe([$rival->getKey()])
        ->and(app(PolicyResolver::class)->overlapping($switchedOff))->toBeEmpty();
});

/**
 * A lead received at the given organization time (11:00 when only a day is
 * given), created by a submission with this attribution (none for null).
 *
 * @param  array<string, string>|null  $attribution
 */
function leadAttributedTo(?array $attribution, string $receivedAt, int $workspaceId): Lead
{
    $lead = Lead::factory()->create(['workspace_id' => $workspaceId, 'received_at' => CarbonImmutable::parse(strlen($receivedAt) === 10 ? $receivedAt.' 11:00' : $receivedAt, TenantContext::timezone())->utc()]);

    if ($attribution !== null) {
        $submission = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id, 'received_at' => $lead->received_at]);
        $submission->attribution()->create(['lead_id' => $lead->id, ...$attribution]);
    }

    return $lead;
}

/**
 * A cross-channel campaign running through December, made of the ad
 * campaign 120001 ("Home loan leads") and the UTM campaign diwali-offer,
 * and an FCFS policy for its leads.
 *
 * @return array{0: MarketingCampaign, 1: DistributionPolicy}
 */
function policyForLinkedCampaign(?string $endsOn = '2026-12-31'): array
{
    $campaign = MarketingCampaign::factory()->create(['starts_on' => '2026-12-01', 'ends_on' => $endsOn]);
    $account = AdAccount::factory()->create(['workspace_id' => $campaign->workspace_id]);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $account->id, 'date' => '2026-12-02', 'campaign_key' => '120001', 'campaign_id' => '120001', 'campaign_name' => 'Home loan leads']);
    $user = User::factory()->admin()->create();
    app(CrossChannelCampaigns::class)->link($campaign, MarketingChannelKind::AdCampaign, ['ad' => json_encode([$account->id, '120001', '', ''])], $user);
    app(CrossChannelCampaigns::class)->link($campaign, MarketingChannelKind::Utm, ['utm_campaign' => 'diwali-offer'], $user);

    return [$campaign, DistributionPolicy::factory()->fcfs()->withConditions(['marketing_campaign_ids' => [$campaign->id]])->create()];
}

it('routes the leads a cross-channel campaign\'s report counts by a policy for that campaign', function (?array $attribution, string $receivedOn, bool $otherClient, bool $routed, ?string $endsOn = '2026-12-31') {
    [$campaign, $policy] = policyForLinkedCampaign($endsOn);

    $lead = leadAttributedTo($attribution, $receivedOn, $otherClient ? Workspace::factory()->create()->id : $campaign->workspace_id);

    expect(app(PolicyResolver::class)->resolve($lead)?->distribution_policy_id)->toBe($routed ? $policy->id : null);
})->with([
    'its ad campaign by id' => [['campaign_id' => '120001'], '2026-12-05', false, true],
    'its ad campaign by name' => [['campaign_name' => 'Home Loan Leads'], '2026-12-05', false, true],
    'its UTM campaign' => [['utm_campaign' => 'Diwali-Offer'], '2026-12-05', false, true],
    'early on its first day, still the day before in UTC' => [['utm_campaign' => 'diwali-offer'], '2026-12-01 03:00', false, true],
    'late on its last day' => [['utm_campaign' => 'diwali-offer'], '2026-12-31 23:30', false, true],
    'the day before it starts' => [['utm_campaign' => 'diwali-offer'], '2026-11-30', false, false],
    'early the day after it ends, still its last day in UTC' => [['utm_campaign' => 'diwali-offer'], '2027-01-01 03:00', false, false],
    'months on, without an end date' => [['utm_campaign' => 'diwali-offer'], '2027-03-01', false, true, null],
    'another ad campaign' => [['campaign_id' => '120009'], '2026-12-05', false, false],
    'another client' => [['utm_campaign' => 'diwali-offer'], '2026-12-05', true, false],
    'no recorded submission' => [null, '2026-12-05', false, false],
]);

it('routes by the submission that created the lead, not a later repeat', function () {
    [$campaign, $policy] = policyForLinkedCampaign();
    $lead = leadAttributedTo(['utm_campaign' => 'diwali-offer'], '2026-12-05', $campaign->workspace_id);
    $repeat = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id, 'received_at' => $lead->received_at->copy()->addHour()]);
    $repeat->attribution()->create(['lead_id' => $lead->id, 'utm_campaign' => 'summer-offer']);

    expect(app(PolicyResolver::class)->resolve($lead)?->distribution_policy_id)->toBe($policy->id);
});

it('tells whether campaign conditions can take the same leads', function (Closure $conditions, bool $overlap) {
    [$first, $second] = $conditions(MarketingCampaign::factory()->create(), MarketingCampaign::factory()->create(), Workspace::factory()->create());
    $resolver = app(PolicyResolver::class);

    expect($resolver->conditionsOverlap($first, $second))->toBe($overlap)
        ->and($resolver->conditionsOverlap($second, $first))->toBe($overlap);
})->with([
    'a shared campaign' => [fn (MarketingCampaign $campaign, MarketingCampaign $other): array => [['marketing_campaign_ids' => [$campaign->id]], ['marketing_campaign_ids' => [$other->id, $campaign->id]]], true],
    'different campaigns' => [fn (MarketingCampaign $campaign, MarketingCampaign $other): array => [['marketing_campaign_ids' => [$campaign->id]], ['marketing_campaign_ids' => [$other->id]]], false],
    'a campaign and every lead' => [fn (MarketingCampaign $campaign): array => [['marketing_campaign_ids' => [$campaign->id]], []], true],
    'a campaign and its client' => [fn (MarketingCampaign $campaign): array => [['marketing_campaign_ids' => [$campaign->id]], ['workspace_ids' => [$campaign->workspace_id]]], true],
    'a campaign and another client' => [fn (MarketingCampaign $campaign, MarketingCampaign $other, Workspace $elsewhere): array => [['marketing_campaign_ids' => [$campaign->id]], ['workspace_ids' => [$elsewhere->id]]], false],
    'a campaign outside its own policy\'s clients' => [fn (MarketingCampaign $campaign, MarketingCampaign $other, Workspace $elsewhere): array => [['workspace_ids' => [$elsewhere->id], 'marketing_campaign_ids' => [$campaign->id]], []], false],
]);
