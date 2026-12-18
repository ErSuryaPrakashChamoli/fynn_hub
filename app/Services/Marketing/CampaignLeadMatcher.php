<?php

namespace App\Services\Marketing;

use App\Enums\MarketingChannelKind;
use App\Models\AdSpendSnapshot;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignChannel;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Whether a lead counts for a cross-channel campaign: the submission that
 * created it matches a linked ad campaign, ad set or ad (every level by its
 * id, or by its name where the lead has no id; a campaign also by UTM
 * campaign equal to its id or name; an ad's ad set only when the lead names
 * one), a linked UTM campaign value, or a linked creator campaign's
 * tracking code. CrossChannelReport counts a campaign's leads by these
 * rules and distribution policies route by them, so a policy for a
 * campaign takes the leads its report counts.
 */
class CampaignLeadMatcher
{
    /**
     * The parts that bring leads, most specific first.
     *
     * @var array<string, int>
     */
    public const array Specificity = [
        MarketingChannelKind::Ad->value => 0,
        MarketingChannelKind::AdSet->value => 1,
        MarketingChannelKind::AdCampaign->value => 2,
        MarketingChannelKind::Utm->value => 3,
        MarketingChannelKind::CreatorCampaign->value => 4,
    ];

    /**
     * Whether the lead counts for one of the campaigns: a campaign of the
     * lead's client, received in its days (organization timezone), and
     * matching one of its parts.
     *
     * @param  list<int>  $campaignIds
     */
    public function countsForAny(Lead $lead, array $campaignIds): bool
    {
        $attribution = $lead->submissions()->orderBy('id')->with('attribution')->first()?->attribution;

        if ($attribution === null) {
            return false;
        }

        $receivedOn = CarbonImmutable::instance($lead->received_at)->setTimezone(TenantContext::timezone())->toDateString();
        $campaigns = MarketingCampaign::query()
            ->whereKey($campaignIds)
            ->where('workspace_id', $lead->workspace_id)
            ->whereDate('starts_on', '<=', $receivedOn)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $receivedOn))
            ->with(['channels' => fn ($query) => $query->with('creatorCampaign')->orderBy('id')])
            ->get();

        foreach ($campaigns as $campaign) {
            foreach ($campaign->channels as $channel) {
                if ($this->leadMatches($channel, $this->matcher($channel), $attribution)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The leads received between two moments that the campaign counts: its
     * client's leads received in its days (organization timezone) whose
     * first submission matches one of its parts.
     *
     * @return list<int>
     */
    public function leadIds(MarketingCampaign $campaign, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $timezone = TenantContext::timezone();
        $start = CarbonImmutable::parse($campaign->starts_on->toDateString(), $timezone)->startOfDay()->utc()->max($from->utc());
        $end = $campaign->ends_on === null ? $until->utc() : CarbonImmutable::parse($campaign->ends_on->toDateString(), $timezone)->endOfDay()->utc()->min($until->utc());
        $parts = $campaign->channels()
            ->with('creatorCampaign')
            ->orderBy('id')
            ->get()
            ->filter(fn (MarketingCampaignChannel $channel): bool => isset(self::Specificity[$channel->kind->value]))
            ->map(fn (MarketingCampaignChannel $channel): array => [$channel, $this->matcher($channel)])
            ->values();

        if ($start->greaterThan($end) || $parts->isEmpty()) {
            return [];
        }

        $ids = [];
        $leads = Lead::query()
            ->select(['id', 'workspace_id'])
            ->where('workspace_id', $campaign->workspace_id)
            ->whereBetween('received_at', [$start, $end])
            ->with(['submissions' => fn ($query) => $query->select(['id', 'lead_id'])->orderBy('id')->with('attribution:id,lead_submission_id,campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,utm_campaign')])
            ->lazyById(500);

        foreach ($leads as $lead) {
            /** @var Lead $lead */
            $attribution = $lead->submissions->first()?->attribution;

            if ($attribution !== null && $parts->contains(fn (array $part): bool => $this->leadMatches($part[0], $part[1], $attribution))) {
                $ids[] = (int) $lead->getKey();
            }
        }

        return $ids;
    }

    /**
     * What identifies a linked ad campaign, ad set or ad on a lead: the id
     * and lower-cased name of each level, names as stored with its spend.
     * Null for other parts.
     *
     * @return array{campaign: array{0: ?string, 1: ?string}, adset: ?array{0: ?string, 1: ?string}, ad: ?array{0: ?string, 1: ?string}}|null
     */
    public function matcher(MarketingCampaignChannel $channel): ?array
    {
        if (! $channel->kind->isAd()) {
            return null;
        }

        $names = AdSpendSnapshot::query()
            ->where('ad_account_id', $channel->ad_account_id)
            ->where('campaign_key', $channel->campaign_key)
            ->when($channel->adset_key !== '', fn ($query) => $query->where('adset_key', $channel->adset_key))
            ->when($channel->ad_key !== '', fn ($query) => $query->where('ad_key', $channel->ad_key))
            ->selectRaw('max(campaign_name) as campaign_name, max(adset_name) as adset_name, max(ad_name) as ad_name')
            ->toBase()
            ->first();

        return [
            'campaign' => [AdSpendSnapshot::idOf($channel->campaign_key), self::name($names?->campaign_name, $channel->campaign_key)],
            'adset' => $channel->adset_key === '' ? null : [AdSpendSnapshot::idOf($channel->adset_key), self::name($names?->adset_name, $channel->adset_key)],
            'ad' => $channel->ad_key === '' ? null : [AdSpendSnapshot::idOf($channel->ad_key), self::name($names?->ad_name, $channel->ad_key)],
        ];
    }

    /**
     * Whether a lead's attribution matches one part of a campaign.
     *
     * @param  array<string, mixed>|null  $matcher  from matcher(), for ad campaigns, ad sets and ads
     */
    public function leadMatches(MarketingCampaignChannel $channel, ?array $matcher, LeadAttribution $attribution): bool
    {
        $utm = mb_strtolower(trim((string) $attribution->utm_campaign));

        return match ($channel->kind) {
            MarketingChannelKind::Utm => $utm !== '' && $utm === $channel->utm_campaign,
            MarketingChannelKind::CreatorCampaign => $utm !== '' && $channel->creatorCampaign !== null && $utm === mb_strtolower(trim($channel->creatorCampaign->tracking_code)),
            default => $matcher !== null && self::adMatches($matcher, $attribution),
        };
    }

    /**
     * Every level of an ad campaign, ad set or ad matches the lead's; for
     * an ad, its ad set only when the lead names one.
     *
     * @param  array{campaign: array{0: ?string, 1: ?string}, adset: ?array{0: ?string, 1: ?string}, ad: ?array{0: ?string, 1: ?string}}  $match
     */
    public static function adMatches(array $match, LeadAttribution $attribution): bool
    {
        [$campaignId, $campaignName] = $match['campaign'];
        $utm = mb_strtolower(trim((string) $attribution->utm_campaign));
        $campaign = self::levelMatches($attribution->campaign_id, $attribution->campaign_name, $campaignId, $campaignName)
            || ($utm !== '' && in_array($utm, array_filter([$campaignId === null ? null : mb_strtolower($campaignId), $campaignName]), true));

        $adsetUnknown = blank($attribution->adset_id) && blank($attribution->adset_name);

        return $campaign
            && ($match['adset'] === null || ($match['ad'] !== null && $adsetUnknown) || self::levelMatches($attribution->adset_id, $attribution->adset_name, ...$match['adset']))
            && ($match['ad'] === null || self::levelMatches($attribution->ad_id, $attribution->ad_name, ...$match['ad']));
    }

    /**
     * The lower-cased name of a level: the name stored with its spend, or
     * the one its key was made from.
     */
    public static function name(?string $stored, string $key): ?string
    {
        if (filled($stored)) {
            return mb_strtolower(trim($stored));
        }

        return str_starts_with($key, 'name:') ? mb_substr($key, 5) : null;
    }

    /**
     * By id when both have one, else by name (lower case).
     */
    private static function levelMatches(?string $leadId, ?string $leadName, ?string $id, ?string $name): bool
    {
        if (filled($leadId) && $id !== null) {
            return mb_strtolower(trim($leadId)) === mb_strtolower($id);
        }

        return filled($leadName) && $name !== null && mb_strtolower(trim($leadName)) === $name;
    }
}
