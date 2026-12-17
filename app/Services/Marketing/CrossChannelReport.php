<?php

namespace App\Services\Marketing;

use App\Enums\LmsMilestone;
use App\Enums\MarketingChannelKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\PublicationStatus;
use App\Models\AdSpendSnapshot;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignChannel;
use App\Models\MarketingClick;
use App\Models\MarketingMessage;
use App\Models\Publication;
use App\Services\Creators\CreatorCampaignReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What a cross-channel campaign cost and brought. Spend counts the days of
 * the campaign (the platform's day) and leads the ones received in them
 * (organization timezone); messages, creator fees and posts of linked
 * campaigns and content count whole.
 *
 * A lead counts for the campaign when the submission that created it
 * matches a linked ad campaign, ad set or ad (every level by its id, or by
 * its name where the lead has no id; a campaign also by UTM campaign equal
 * to its id or name; an ad's ad set only when the lead names one), a
 * linked UTM campaign value, or a linked creator campaign's tracking code. Each lead counts once, for the most specific
 * part it matches.
 *
 * A confirmed outcome is a lead the LMS reports as disbursed. Its value is
 * the campaign's fixed amount per outcome plus its percentage of the amount
 * disbursed; the percentage applies only when the campaign is in the
 * currency the LMS reports amounts in. ROAS is that value over the ad spend
 * in the campaign's currency; spend and fees in other currencies are shown
 * apart and never added in.
 */
class CrossChannelReport
{
    /**
     * Reports already built, by campaign ID.
     *
     * @var array<int, array{summary: array<string, mixed>, channels: Collection<int, array<string, mixed>>, ads: Collection<int, array<string, mixed>>}>
     */
    private array $built = [];

    public function __construct(private CreatorCampaignReport $creators) {}

    /**
     * The days the campaign's spend and leads count for: its start to its
     * end, or to today while it runs.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function period(MarketingCampaign $campaign): array
    {
        $today = CarbonImmutable::now(TenantContext::timezone())->startOfDay();
        $from = CarbonImmutable::parse($campaign->starts_on->toDateString());
        $until = $campaign->ends_on === null ? $today : CarbonImmutable::parse($campaign->ends_on->toDateString());

        return [$from, $until->toDateString() > $today->toDateString() ? CarbonImmutable::parse($today->toDateString()) : $until];
    }

    /**
     * @return array{currency: string, from: string, until: string, budget: ?float, ad_spend: float, creator_cost: float, total_cost: float, budget_used: ?float, other_currencies: array<string, float>, impressions: int, clicks: int, ctr: ?float, cpc: ?float, leads: int, qualified: int, outcomes: int, disbursed: float, outcome_value: ?float, roas: ?float, cpl: ?float, cpql: ?float, cost_per_outcome: ?float, messages_sent: int, messages_clicked: int, posts_published: int, notes: list<string>}
     */
    public function summary(MarketingCampaign $campaign): array
    {
        return $this->build($campaign)['summary'];
    }

    /**
     * One row per linked part, in the order they were added.
     *
     * @return Collection<int, array{id: int, kind: MarketingChannelKind, label: string, currency: ?string, budget: ?float, spend: ?float, budget_used: ?float, impressions: ?int, clicks: ?int, ctr: ?float, cpc: ?float, leads: ?int, qualified: ?int, outcomes: ?int, detail: ?string}>
     */
    public function channels(MarketingCampaign $campaign): Collection
    {
        return $this->build($campaign)['channels'];
    }

    /**
     * One row per ad within the linked ad campaigns, ad sets and ads, for
     * spend stored per ad; most spent first.
     *
     * @return Collection<int, array{account: string, campaign: string, ad_set: ?string, ad: string, currency: string, spend: float, impressions: int, clicks: int, ctr: ?float, cpc: ?float, leads: int, qualified: int, cpl: ?float}>
     */
    public function ads(MarketingCampaign $campaign): Collection
    {
        return $this->build($campaign)['ads'];
    }

    /**
     * @return array{summary: array<string, mixed>, channels: Collection<int, array<string, mixed>>, ads: Collection<int, array<string, mixed>>}
     */
    private function build(MarketingCampaign $campaign): array
    {
        if (isset($this->built[$campaign->getKey()])) {
            return $this->built[$campaign->getKey()];
        }

        [$from, $until] = $this->period($campaign);
        $channels = $campaign->channels()->with(['adAccount', 'creatorCampaign'])->orderBy('id')->get();
        $rows = [];
        $ads = [];

        foreach ($channels as $channel) {
            $rows[$channel->getKey()] = $this->emptyRow($channel);

            if ($channel->kind->isAd() && $channel->adAccount !== null) {
                [$rows[$channel->getKey()], $channelAds, $matcher] = $this->spend($channel, $from, $until, $rows[$channel->getKey()]);
                $rows[$channel->getKey()]['matcher'] = $matcher;
                $ads = [...$ads, ...$channelAds];
            }
        }

        $this->addMessages($channels, $rows);
        $this->addCreatorCosts($channels, $rows);
        $this->addPosts($channels, $rows);
        $leads = $this->addLeads($campaign, $channels, $rows, $ads, $from, $until);

        $summary = $this->summarise($campaign, $rows, $leads, $from, $until);
        $channelRows = collect($rows)->map(function (array $row): array {
            unset($row['matcher']);

            return $row;
        })->values();
        $adRows = collect($ads)
            ->map(function (array $ad): array {
                unset($ad['match']);

                return [...$ad, 'cpl' => $ad['leads'] > 0 ? round($ad['spend'] / $ad['leads'], 2) : null];
            })
            ->sortByDesc('spend')
            ->values();

        return $this->built[$campaign->getKey()] = ['summary' => $summary, 'channels' => $channelRows, 'ads' => $adRows];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyRow(MarketingCampaignChannel $channel): array
    {
        $isAd = $channel->kind->isAd();
        $bringsLeads = $isAd || in_array($channel->kind, [MarketingChannelKind::Utm, MarketingChannelKind::CreatorCampaign], true);

        return [
            'id' => $channel->getKey(),
            'kind' => $channel->kind,
            'label' => $channel->label,
            'currency' => $isAd ? $channel->adAccount?->currency : null,
            'budget' => $channel->budget === null ? null : (float) $channel->budget,
            'spend' => $isAd ? 0.0 : null,
            'budget_used' => null,
            'impressions' => $isAd ? 0 : null,
            'clicks' => $isAd ? 0 : null,
            'ctr' => null,
            'cpc' => null,
            'leads' => $bringsLeads ? 0 : null,
            'qualified' => $bringsLeads ? 0 : null,
            'outcomes' => $bringsLeads ? 0 : null,
            'detail' => null,
            'matcher' => null,
        ];
    }

    /**
     * The channel's spend in the period, its ads, and what identifies it
     * on a lead.
     *
     * @param  array<string, mixed>  $row
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: array{campaign: array{0: ?string, 1: ?string}, adset: ?array{0: ?string, 1: ?string}, ad: ?array{0: ?string, 1: ?string}}}
     */
    private function spend(MarketingCampaignChannel $channel, CarbonImmutable $from, CarbonImmutable $until, array $row): array
    {
        $scope = fn () => AdSpendSnapshot::query()
            ->where('ad_account_id', $channel->ad_account_id)
            ->where('campaign_key', $channel->campaign_key)
            ->when($channel->adset_key !== '', fn ($query) => $query->where('adset_key', $channel->adset_key))
            ->when($channel->ad_key !== '', fn ($query) => $query->where('ad_key', $channel->ad_key));
        $names = $scope()->selectRaw('max(campaign_name) as campaign_name, max(adset_name) as adset_name, max(ad_name) as ad_name')->toBase()->first();
        $figures = $scope()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $until->toDateString())
            ->groupBy('adset_key', 'ad_key')
            ->selectRaw('adset_key, ad_key, max(campaign_name) as campaign_name, max(adset_name) as adset_name, max(ad_name) as ad_name, sum(spend) as spend, sum(impressions) as impressions, sum(clicks) as clicks')
            ->toBase()
            ->get();

        $row['spend'] = round((float) $figures->sum('spend'), 2);
        $row['impressions'] = (int) $figures->sum('impressions');
        $row['clicks'] = (int) $figures->sum('clicks');
        $campaignLevel = [AdSpendSnapshot::idOf($channel->campaign_key), self::name($names?->campaign_name, $channel->campaign_key)];
        $matcher = [
            'campaign' => $campaignLevel,
            'adset' => $channel->adset_key === '' ? null : [AdSpendSnapshot::idOf($channel->adset_key), self::name($names?->adset_name, $channel->adset_key)],
            'ad' => $channel->ad_key === '' ? null : [AdSpendSnapshot::idOf($channel->ad_key), self::name($names?->ad_name, $channel->ad_key)],
        ];

        $ads = $figures
            ->filter(fn (object $figure): bool => $figure->ad_key !== '')
            ->map(fn (object $figure): array => [
                'account' => $channel->adAccount->name,
                'campaign' => $figure->campaign_name ?? $channel->campaign_key,
                'ad_set' => $figure->adset_key === '' ? null : ($figure->adset_name ?? $figure->adset_key),
                'ad' => $figure->ad_name ?? $figure->ad_key,
                'currency' => $channel->adAccount->currency,
                'spend' => round((float) $figure->spend, 2),
                'impressions' => (int) $figure->impressions,
                'clicks' => (int) $figure->clicks,
                'ctr' => (int) $figure->impressions > 0 ? round((int) $figure->clicks / (int) $figure->impressions * 100, 2) : null,
                'cpc' => (int) $figure->clicks > 0 ? round((float) $figure->spend / (int) $figure->clicks, 2) : null,
                'leads' => 0,
                'qualified' => 0,
                'match' => [
                    'campaign' => $campaignLevel,
                    'adset' => $figure->adset_key === '' ? null : [AdSpendSnapshot::idOf($figure->adset_key), self::name($figure->adset_name, $figure->adset_key)],
                    'ad' => [AdSpendSnapshot::idOf($figure->ad_key), self::name($figure->ad_name, $figure->ad_key)],
                ],
            ])
            ->values()
            ->all();

        return [$row, $ads, $matcher];
    }

    /**
     * @param  Collection<int, MarketingCampaignChannel>  $channels
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function addMessages(Collection $channels, array &$rows): void
    {
        $byCampaign = $channels->where('kind', MarketingChannelKind::MessageCampaign)->keyBy('campaign_id');

        if ($byCampaign->isEmpty()) {
            return;
        }

        $sent = MarketingMessage::query()
            ->whereIn('campaign_id', $byCampaign->keys())
            ->where('status', MarketingMessageStatus::Sent)
            ->selectRaw('campaign_id, count(*) as total')
            ->groupBy('campaign_id')
            ->toBase()
            ->pluck('total', 'campaign_id');
        $clicked = MarketingClick::query()
            ->join('marketing_messages', 'marketing_messages.id', '=', 'marketing_clicks.marketing_message_id')
            ->whereIn('marketing_messages.campaign_id', $byCampaign->keys())
            ->selectRaw('marketing_messages.campaign_id, count(distinct marketing_clicks.marketing_message_id) as total')
            ->groupBy('marketing_messages.campaign_id')
            ->toBase()
            ->pluck('total', 'campaign_id');

        foreach ($byCampaign as $campaignId => $channel) {
            $rows[$channel->getKey()]['messages_sent'] = (int) ($sent[$campaignId] ?? 0);
            $rows[$channel->getKey()]['messages_clicked'] = (int) ($clicked[$campaignId] ?? 0);
            $rows[$channel->getKey()]['detail'] = number_format((int) ($sent[$campaignId] ?? 0)).' sent, '.number_format((int) ($clicked[$campaignId] ?? 0)).' clicked';
        }
    }

    /**
     * @param  Collection<int, MarketingCampaignChannel>  $channels
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function addCreatorCosts(Collection $channels, array &$rows): void
    {
        foreach ($channels->where('kind', MarketingChannelKind::CreatorCampaign) as $channel) {
            if ($channel->creatorCampaign === null) {
                continue;
            }

            $cost = $this->creators->summary($channel->creatorCampaign)['cost'];
            $rows[$channel->getKey()]['currency'] = $channel->creatorCampaign->currency;
            $rows[$channel->getKey()]['spend'] = $cost;
            $rows[$channel->getKey()]['detail'] = 'Agreed creator fees';
        }
    }

    /**
     * @param  Collection<int, MarketingCampaignChannel>  $channels
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function addPosts(Collection $channels, array &$rows): void
    {
        $byItem = $channels->where('kind', MarketingChannelKind::Content)->keyBy('content_item_id');

        if ($byItem->isEmpty()) {
            return;
        }

        $published = Publication::query()
            ->whereIn('content_item_id', $byItem->keys())
            ->where('status', PublicationStatus::Published)
            ->selectRaw('content_item_id, count(*) as total')
            ->groupBy('content_item_id')
            ->toBase()
            ->pluck('total', 'content_item_id');

        foreach ($byItem as $itemId => $channel) {
            $count = (int) ($published[$itemId] ?? 0);
            $rows[$channel->getKey()]['posts_published'] = $count;
            $rows[$channel->getKey()]['detail'] = $count === 1 ? '1 post published' : "{$count} posts published";
        }
    }

    /**
     * Count each lead of the period once, for the most specific part it
     * matches, and for its ad.
     *
     * @param  Collection<int, MarketingCampaignChannel>  $channels
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $ads
     * @return array{leads: int, qualified: int, outcomes: int, disbursed: float}
     */
    private function addLeads(MarketingCampaign $campaign, Collection $channels, array &$rows, array &$ads, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $totals = ['leads' => 0, 'qualified' => 0, 'outcomes' => 0, 'disbursed' => 0.0];
        $specificity = [MarketingChannelKind::Ad->value => 0, MarketingChannelKind::AdSet->value => 1, MarketingChannelKind::AdCampaign->value => 2, MarketingChannelKind::Utm->value => 3, MarketingChannelKind::CreatorCampaign->value => 4];
        $candidates = $channels
            ->filter(fn (MarketingCampaignChannel $channel): bool => isset($specificity[$channel->kind->value]))
            ->filter(fn (MarketingCampaignChannel $channel): bool => ! $channel->kind->isAd() || $rows[$channel->getKey()]['matcher'] !== null)
            ->sortBy(fn (MarketingCampaignChannel $channel): string => $specificity[$channel->kind->value].'-'.str_pad((string) $channel->getKey(), 12, '0', STR_PAD_LEFT))
            ->values();

        if ($candidates->isEmpty()) {
            return $totals;
        }

        $timezone = TenantContext::timezone();
        $leads = Lead::query()
            ->select(['id', 'workspace_id', 'lms_milestone'])
            ->where('workspace_id', $campaign->workspace_id)
            ->whereBetween('received_at', [CarbonImmutable::parse($from->toDateString(), $timezone)->startOfDay()->utc(), CarbonImmutable::parse($until->toDateString(), $timezone)->endOfDay()->utc()])
            ->with([
                'submissions' => fn ($query) => $query->select(['id', 'lead_id'])->orderBy('id')->with('attribution:id,lead_submission_id,campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,utm_campaign'),
                'lmsState:id,lead_id,disbursed_at,disbursed_amount',
            ])
            ->lazyById(500);

        foreach ($leads as $lead) {
            /** @var Lead $lead */
            $attribution = $lead->submissions->first()?->attribution;

            if ($attribution === null) {
                continue;
            }

            $channel = $candidates->first(fn (MarketingCampaignChannel $channel): bool => $this->leadMatches($channel, $rows[$channel->getKey()]['matcher'], $attribution));

            if ($channel === null) {
                continue;
            }

            $qualified = ($lead->lms_milestone?->rank() ?? 0) >= LmsMilestone::Qualified->rank();
            $disbursed = $lead->lmsState?->disbursed_at !== null;
            $totals['leads']++;
            $totals['qualified'] += (int) $qualified;
            $rows[$channel->getKey()]['leads']++;
            $rows[$channel->getKey()]['qualified'] += (int) $qualified;

            if ($disbursed) {
                $totals['outcomes']++;
                $totals['disbursed'] += (float) $lead->lmsState->disbursed_amount;
                $rows[$channel->getKey()]['outcomes']++;
            }

            foreach ($ads as $index => $ad) {
                if (self::adMatches($ad['match'], $attribution)) {
                    $ads[$index]['leads']++;
                    $ads[$index]['qualified'] += (int) $qualified;

                    break;
                }
            }
        }

        $totals['disbursed'] = round($totals['disbursed'], 2);

        return $totals;
    }

    /**
     * @param  array<string, mixed>|null  $matcher
     */
    private function leadMatches(MarketingCampaignChannel $channel, ?array $matcher, LeadAttribution $attribution): bool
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
    private static function adMatches(array $match, LeadAttribution $attribution): bool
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
     * By id when both have one, else by name (lower case).
     */
    private static function levelMatches(?string $leadId, ?string $leadName, ?string $id, ?string $name): bool
    {
        if (filled($leadId) && $id !== null) {
            return mb_strtolower(trim($leadId)) === mb_strtolower($id);
        }

        return filled($leadName) && $name !== null && mb_strtolower(trim($leadName)) === $name;
    }

    /**
     * The lower-cased name of a level: the name stored with its spend, or
     * the one its key was made from.
     */
    private static function name(?string $stored, string $key): ?string
    {
        if (filled($stored)) {
            return mb_strtolower(trim($stored));
        }

        return str_starts_with($key, 'name:') ? mb_substr($key, 5) : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{leads: int, qualified: int, outcomes: int, disbursed: float}  $leads
     * @return array<string, mixed>
     */
    private function summarise(MarketingCampaign $campaign, array &$rows, array $leads, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $currency = strtoupper($campaign->currency);
        $adSpend = 0.0;
        $creatorCost = 0.0;
        $impressions = 0;
        $clicks = 0;
        $other = [];
        $notes = [];

        foreach ($rows as $id => $row) {
            if ($row['spend'] !== null) {
                $rows[$id]['budget_used'] = $row['budget'] !== null && $row['budget'] > 0 ? round($row['spend'] / $row['budget'] * 100, 1) : null;
            }

            if ($row['kind']->isAd()) {
                $rows[$id]['ctr'] = $row['impressions'] > 0 ? round($row['clicks'] / $row['impressions'] * 100, 2) : null;
                $rows[$id]['cpc'] = $row['clicks'] > 0 ? round($row['spend'] / $row['clicks'], 2) : null;
            }

            if ($row['spend'] === null || $row['currency'] === null) {
                continue;
            }

            if (strtoupper($row['currency']) !== $currency) {
                $other[strtoupper($row['currency'])] = round(($other[strtoupper($row['currency'])] ?? 0) + $row['spend'], 2);

                continue;
            }

            if ($row['kind']->isAd()) {
                $adSpend += $row['spend'];
                $impressions += $row['impressions'];
                $clicks += $row['clicks'];
            } else {
                $creatorCost += $row['spend'];
            }
        }

        $adSpend = round($adSpend, 2);
        $creatorCost = round($creatorCost, 2);
        $totalCost = round($adSpend + $creatorCost, 2);
        $budget = $campaign->budget === null ? null : (float) $campaign->budget;
        $fixed = $campaign->outcome_value_fixed === null ? null : (float) $campaign->outcome_value_fixed;
        $percent = $campaign->outcome_value_percent === null ? null : (float) $campaign->outcome_value_percent;
        $percentApplies = $percent !== null && $currency === strtoupper((string) config('fynnhub.lms.amount_currency'));
        $outcomeValue = $fixed === null && ! $percentApplies ? null : round(($fixed ?? 0) * $leads['outcomes'] + ($percentApplies ? $percent / 100 * $leads['disbursed'] : 0), 2);

        if ($other !== []) {
            $notes[] = 'Spend and fees in '.implode(', ', array_keys($other))." are shown apart: they are not in {$currency} and are not in the totals.";
        }

        if ($percent !== null && ! $percentApplies) {
            $notes[] = 'The LMS reports disbursed amounts in '.config('fynnhub.lms.amount_currency').", so the percentage of them is not counted for a campaign in {$currency}.";
        }

        return [
            'currency' => $currency,
            'from' => $from->toDateString(),
            'until' => $until->toDateString(),
            'budget' => $budget,
            'ad_spend' => $adSpend,
            'creator_cost' => $creatorCost,
            'total_cost' => $totalCost,
            'budget_used' => $budget !== null && $budget > 0 ? round($totalCost / $budget * 100, 1) : null,
            'other_currencies' => $other,
            'impressions' => $impressions,
            'clicks' => $clicks,
            'ctr' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : null,
            'cpc' => $clicks > 0 ? round($adSpend / $clicks, 2) : null,
            'leads' => $leads['leads'],
            'qualified' => $leads['qualified'],
            'outcomes' => $leads['outcomes'],
            'disbursed' => $leads['disbursed'],
            'outcome_value' => $outcomeValue,
            'roas' => $outcomeValue !== null && $adSpend > 0 ? round($outcomeValue / $adSpend, 2) : null,
            'cpl' => $leads['leads'] > 0 && $totalCost > 0 ? round($totalCost / $leads['leads'], 2) : null,
            'cpql' => $leads['qualified'] > 0 && $totalCost > 0 ? round($totalCost / $leads['qualified'], 2) : null,
            'cost_per_outcome' => $leads['outcomes'] > 0 && $totalCost > 0 ? round($totalCost / $leads['outcomes'], 2) : null,
            'messages_sent' => (int) collect($rows)->sum(fn (array $row): int => $row['messages_sent'] ?? 0),
            'messages_clicked' => (int) collect($rows)->sum(fn (array $row): int => $row['messages_clicked'] ?? 0),
            'posts_published' => (int) collect($rows)->sum(fn (array $row): int => $row['posts_published'] ?? 0),
            'notes' => $notes,
        ];
    }
}
