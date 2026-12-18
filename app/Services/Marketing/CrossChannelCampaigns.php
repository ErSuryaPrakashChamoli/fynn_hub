<?php

namespace App\Services\Marketing;

use App\Enums\MarketingChannelKind;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\CreatorCampaign;
use App\Models\DistributionPolicy;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignChannel;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\Entitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Links the parts of a cross-channel campaign. Each linked thing belongs to
 * one campaign of a client at most, and ad campaigns, ad sets and ads never
 * overlap (an ad set and its campaign, in the same or another campaign), so
 * no spend or lead is counted twice.
 */
class CrossChannelCampaigns
{
    /**
     * Ad options offered at most, most recently spent first.
     */
    public const int MaxAdOptions = 500;

    public function __construct(private Entitlements $entitlements, private AuditLogger $audit) {}

    /**
     * @param  array{ad?: ?string, utm_campaign?: ?string, campaign_id?: int|string|null, creator_campaign_id?: int|string|null, content_item_id?: int|string|null, budget?: mixed}  $data  `ad`: an option value of adOptions()
     *
     * @throws ValidationException
     */
    public function link(MarketingCampaign $campaign, MarketingChannelKind $kind, array $data, User $actor): MarketingCampaignChannel
    {
        if (! $this->entitlements->allows($kind->feature())) {
            throw ValidationException::withMessages(['kind' => 'Your plan does not include '.mb_lcfirst($kind->feature()->getLabel()).'.']);
        }

        $budget = $data['budget'] ?? null;

        if (filled($budget) && (! $kind->isAd() || ! is_numeric($budget) || (float) $budget < 0)) {
            throw ValidationException::withMessages(['budget' => $kind->isAd() ? 'The budget must be an amount of 0 or more.' : 'Only ad campaigns, ad sets and ads have a budget of their own.']);
        }

        $attributes = [
            ...match ($kind) {
                MarketingChannelKind::AdCampaign, MarketingChannelKind::AdSet, MarketingChannelKind::Ad => $this->ad($campaign, $kind, (string) ($data['ad'] ?? '')),
                MarketingChannelKind::Utm => $this->utm((string) ($data['utm_campaign'] ?? '')),
                MarketingChannelKind::MessageCampaign => $this->linked(Campaign::class, $campaign, $data['campaign_id'] ?? null, 'campaign_id', 'message', 'name'),
                MarketingChannelKind::CreatorCampaign => $this->linked(CreatorCampaign::class, $campaign, $data['creator_campaign_id'] ?? null, 'creator_campaign_id', 'creator', 'name'),
                MarketingChannelKind::Content => $this->linked(ContentItem::class, $campaign, $data['content_item_id'] ?? null, 'content_item_id', 'content', 'title'),
            },
            'kind' => $kind,
            'budget' => filled($budget) ? round((float) $budget, 2) : null,
        ];

        return DB::transaction(function () use ($campaign, $kind, $attributes, $actor): MarketingCampaignChannel {
            MarketingCampaign::query()->whereKey($campaign->getKey())->lockForUpdate()->first();

            $taken = MarketingCampaignChannel::query()
                ->where('workspace_id', $campaign->workspace_id)
                ->where('link_key', $attributes['link_key'])
                ->with('marketingCampaign:id,name')
                ->first();

            if ($taken !== null) {
                throw ValidationException::withMessages(['kind' => "\"{$taken->label}\" is already part of \"{$taken->marketingCampaign->name}\"."]);
            }

            if ($kind->isAd()) {
                $this->refuseOverlap($campaign, $attributes);
            }

            $channel = $campaign->channels()->create([...$attributes, 'workspace_id' => $campaign->workspace_id]);

            $this->audit->log('marketing_campaign.channel_linked', "{$kind->getLabel()} \"{$channel->label}\" added to \"{$campaign->name}\"", $campaign, [
                'channel_id' => $channel->getKey(),
                'kind' => $kind->value,
                'budget' => $attributes['budget'],
            ], $actor);

            return $channel;
        });
    }

    /**
     * Deletes a campaign with its list of parts. Refused while a
     * distribution policy routes the campaign's leads, which would quietly
     * stop matching them.
     *
     * @throws ValidationException
     */
    public function delete(MarketingCampaign $campaign): bool
    {
        $policy = DistributionPolicy::query()
            ->orderBy('id')
            ->get(['id', 'name', 'conditions'])
            ->first(fn (DistributionPolicy $policy): bool => in_array($campaign->getKey(), array_map(intval(...), (array) data_get($policy->conditions, 'marketing_campaign_ids', [])), true));

        if ($policy !== null) {
            throw ValidationException::withMessages(['campaign' => "The distribution policy \"{$policy->name}\" routes this campaign's leads. Take the campaign out of the policy first."]);
        }

        return (bool) $campaign->delete();
    }

    /**
     * @throws ValidationException
     */
    public function setBudget(MarketingCampaignChannel $channel, mixed $budget, User $actor): void
    {
        if (! $channel->kind->isAd()) {
            throw ValidationException::withMessages(['budget' => 'Only ad campaigns, ad sets and ads have a budget of their own.']);
        }

        if (filled($budget) && (! is_numeric($budget) || (float) $budget < 0)) {
            throw ValidationException::withMessages(['budget' => 'The budget must be an amount of 0 or more.']);
        }

        $before = $channel->budget;
        $channel->forceFill(['budget' => filled($budget) ? round((float) $budget, 2) : null])->save();

        $this->audit->log('marketing_campaign.channel_budget_changed', "Budget of \"{$channel->label}\" changed", $channel->marketingCampaign, [
            'channel_id' => $channel->getKey(),
            'from' => $before,
            'to' => $channel->budget,
        ], $actor);
    }

    public function unlink(MarketingCampaignChannel $channel, User $actor): void
    {
        $campaign = $channel->marketingCampaign;
        $channel->delete();

        $this->audit->log('marketing_campaign.channel_unlinked', "{$channel->kind->getLabel()} \"{$channel->label}\" taken out of \"{$campaign->name}\"", $campaign, [
            'channel_id' => $channel->getKey(),
            'kind' => $channel->kind->value,
        ], $actor);
    }

    /**
     * The ad campaigns, ad sets or ads of a client's ad accounts that have
     * spend stored, labelled with the account and the levels above.
     *
     * @return array<string, string> option value => label
     */
    public function adOptions(int $workspaceId, MarketingChannelKind $kind): array
    {
        $levels = match ($kind) {
            MarketingChannelKind::AdCampaign => ['campaign_key'],
            MarketingChannelKind::AdSet => ['campaign_key', 'adset_key'],
            MarketingChannelKind::Ad => ['campaign_key', 'adset_key', 'ad_key'],
            default => [],
        };

        if ($levels === []) {
            return [];
        }

        $accounts = AdAccount::query()->where('workspace_id', $workspaceId)->pluck('name', 'id');

        return AdSpendSnapshot::query()
            ->whereIn('ad_account_id', $accounts->keys())
            ->when(in_array('adset_key', $levels, true), fn ($query) => $query->where('adset_key', '!=', ''))
            ->when(in_array('ad_key', $levels, true), fn ($query) => $query->where('ad_key', '!=', ''))
            ->groupBy('ad_account_id', ...$levels)
            ->selectRaw('ad_account_id, '.implode(', ', $levels).', max(campaign_name) as campaign_name, max(adset_name) as adset_name, max(ad_name) as ad_name, max(date) as last_day')
            ->orderByDesc('last_day')
            ->limit(self::MaxAdOptions)
            ->toBase()
            ->get()
            ->mapWithKeys(function (object $row) use ($accounts): array {
                $keys = [(int) $row->ad_account_id, (string) $row->campaign_key, (string) ($row->adset_key ?? ''), (string) ($row->ad_key ?? '')];

                return [json_encode($keys, JSON_THROW_ON_ERROR) => $accounts[$row->ad_account_id].' · '.self::adLabel($row, $keys)];
            })
            ->all();
    }

    /**
     * "Campaign › Ad set › Ad", with keys standing in for missing names.
     *
     * @param  array{0: int, 1: string, 2: string, 3: string}  $keys
     */
    private static function adLabel(object $row, array $keys): string
    {
        return collect([
            $row->campaign_name ?? $keys[1],
            $keys[2] === '' ? null : ($row->adset_name ?? $keys[2]),
            $keys[3] === '' ? null : ($row->ad_name ?? $keys[3]),
        ])->filter()->implode(' › ');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function ad(MarketingCampaign $campaign, MarketingChannelKind $kind, string $option): array
    {
        $keys = json_decode($option, true);
        $depth = match ($kind) {
            MarketingChannelKind::AdCampaign => 1,
            MarketingChannelKind::AdSet => 2,
            default => 3,
        };

        if (! is_array($keys) || count($keys) !== 4 || ! is_int($keys[0]) || ! array_is_list($keys)
            || array_filter(array_slice($keys, 1), fn (mixed $key): bool => ! is_string($key)) !== []) {
            throw ValidationException::withMessages(['ad' => "Choose the {$this->noun($kind)}."]);
        }

        [$accountId, $campaignKey, $adsetKey, $adKey] = [$keys[0], $keys[1], $depth >= 2 ? $keys[2] : '', $depth >= 3 ? $keys[3] : ''];
        $account = AdAccount::query()->where('workspace_id', $campaign->workspace_id)->find($accountId);

        if ($account === null || $campaignKey === '' || ($depth >= 2 && $adsetKey === '') || ($depth >= 3 && $adKey === '')) {
            throw ValidationException::withMessages(['ad' => "Choose the {$this->noun($kind)} from an ad account of this client."]);
        }

        $snapshot = AdSpendSnapshot::query()
            ->where('ad_account_id', $account->getKey())
            ->where('campaign_key', $campaignKey)
            ->when($depth >= 2, fn ($query) => $query->where('adset_key', $adsetKey))
            ->when($depth >= 3, fn ($query) => $query->where('ad_key', $adKey))
            ->latest('date')
            ->first(['campaign_name', 'adset_name', 'ad_name']);

        if ($snapshot === null) {
            throw ValidationException::withMessages(['ad' => "No spend is stored for this {$this->noun($kind)}. Import or read its spend first."]);
        }

        return [
            'ad_account_id' => $account->getKey(),
            'campaign_key' => $campaignKey,
            'adset_key' => $adsetKey,
            'ad_key' => $adKey,
            'link_key' => 'ad:'.implode('|', [$account->getKey(), $campaignKey, $adsetKey, $adKey]),
            'label' => mb_substr(self::adLabel($snapshot, [$account->getKey(), $campaignKey, $adsetKey, $adKey]), 0, 255),
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function utm(string $value): array
    {
        $value = mb_strtolower(trim($value));

        if ($value === '' || mb_strlen($value) > 150) {
            throw ValidationException::withMessages(['utm_campaign' => 'Enter the UTM campaign value, up to 150 characters.']);
        }

        return ['utm_campaign' => $value, 'link_key' => 'utm:'.$value, 'label' => $value];
    }

    /**
     * A message campaign, creator campaign or content item of the client.
     *
     * @param  class-string<Campaign|CreatorCampaign|ContentItem>  $model
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function linked(string $model, MarketingCampaign $campaign, int|string|null $id, string $column, string $prefix, string $labelColumn): array
    {
        $record = filled($id) ? $model::query()->where('workspace_id', $campaign->workspace_id)->find($id) : null;

        if ($record === null) {
            throw ValidationException::withMessages([$column => 'Choose one of this client\'s.']);
        }

        return [
            $column => $record->getKey(),
            'link_key' => $prefix.':'.$record->getKey(),
            'label' => mb_substr((string) $record->getAttribute($labelColumn), 0, 255),
        ];
    }

    /**
     * An ad set and its campaign, or an ad and its ad set, in the same
     * client: their spend would be counted twice.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws ValidationException
     */
    private function refuseOverlap(MarketingCampaign $campaign, array $attributes): void
    {
        $overlapping = MarketingCampaignChannel::query()
            ->where('ad_account_id', $attributes['ad_account_id'])
            ->where('campaign_key', $attributes['campaign_key'])
            ->where('workspace_id', $campaign->workspace_id)
            ->lockForUpdate()
            ->with('marketingCampaign:id,name')
            ->get()
            ->first(fn (MarketingCampaignChannel $channel): bool => ($channel->adset_key === '' || $attributes['adset_key'] === '' || $channel->adset_key === $attributes['adset_key'])
                && ($channel->ad_key === '' || $attributes['ad_key'] === '' || $channel->ad_key === $attributes['ad_key']));

        if ($overlapping !== null) {
            throw ValidationException::withMessages(['ad' => "It overlaps the {$this->noun($overlapping->kind)} \"{$overlapping->label}\" in \"{$overlapping->marketingCampaign->name}\", so its spend would be counted twice."]);
        }
    }

    private function noun(MarketingChannelKind $kind): string
    {
        return mb_lcfirst($kind->getLabel());
    }
}
