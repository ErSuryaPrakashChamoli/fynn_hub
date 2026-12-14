<?php

namespace App\Services\Ads;

use App\Enums\AdPlatform;
use App\Enums\LmsMilestone;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\Lead;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Spend against the leads it brought, campaign by campaign: cost per lead
 * (CPL) and per qualified lead (CPQL, the lead reached "qualified" in the
 * LMS). A lead counts for the campaign of the submission that created it,
 * matched by the campaign ID of a lead form, or by its UTM campaign equal
 * to the campaign's ID or name. Leads are counted by the day FynnHub
 * received them (organization timezone); spend by the platform's day.
 * Amounts are never added up across currencies.
 */
class AdPerformanceReport
{
    /**
     * @return Collection<int, array{key: string, ad_account_id: int, workspace_id: int, account: string, platform: string, campaign: string, campaign_id: ?string, currency: string, spend: float, impressions: int, clicks: int, reported_leads: int, leads: int, qualified: int, ctr: ?float, cpc: ?float, cpl: ?float, cpql: ?float}>
     */
    public function campaigns(CarbonImmutable $from, CarbonImmutable $until, ?int $workspaceId = null, ?AdPlatform $platform = null): Collection
    {
        $accounts = AdAccount::query()
            ->when($workspaceId, fn ($query) => $query->where('workspace_id', $workspaceId))
            ->when($platform, fn ($query) => $query->where('platform', $platform))
            ->get()
            ->keyBy('id');

        if ($accounts->isEmpty()) {
            return collect();
        }

        $rows = AdSpendSnapshot::query()
            ->whereIn('ad_account_id', $accounts->keys())
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $until->toDateString())
            ->groupBy('ad_account_id', 'campaign_key')
            ->selectRaw('ad_account_id, campaign_key, max(campaign_id) as campaign_id, max(campaign_name) as campaign_name, sum(spend) as spend, sum(impressions) as impressions, sum(clicks) as clicks, sum(reported_leads) as reported_leads')
            ->toBase()
            ->get()
            ->map(function (object $row) use ($accounts): array {
                $account = $accounts[$row->ad_account_id];

                return [
                    'key' => $row->ad_account_id.'|'.$row->campaign_key,
                    'ad_account_id' => (int) $row->ad_account_id,
                    'workspace_id' => $account->workspace_id,
                    'account' => $account->name,
                    'platform' => $account->platform->getLabel(),
                    'campaign' => $row->campaign_name ?? $row->campaign_id ?? '—',
                    'campaign_id' => $row->campaign_id,
                    'currency' => $account->currency,
                    'spend' => round((float) $row->spend, 2),
                    'impressions' => (int) $row->impressions,
                    'clicks' => (int) $row->clicks,
                    'reported_leads' => (int) $row->reported_leads,
                    'leads' => 0,
                    'qualified' => 0,
                ];
            })
            ->keyBy('key')
            ->all();

        foreach ($this->leadsByCampaign($rows, $from, $until) as $key => [$leads, $qualified]) {
            $rows[$key]['leads'] = $leads;
            $rows[$key]['qualified'] = $qualified;
        }

        return collect($rows)
            ->map(fn (array $row): array => [
                ...$row,
                'ctr' => $row['impressions'] > 0 ? round($row['clicks'] / $row['impressions'] * 100, 2) : null,
                'cpc' => $row['clicks'] > 0 ? round($row['spend'] / $row['clicks'], 2) : null,
                'cpl' => $row['leads'] > 0 ? round($row['spend'] / $row['leads'], 2) : null,
                'cpql' => $row['qualified'] > 0 ? round($row['spend'] / $row['qualified'], 2) : null,
            ])
            ->sortByDesc('spend')
            ->values();
    }

    /**
     * Campaign rows added up per currency.
     *
     * @param  Collection<int, array<string, mixed>>  $campaigns
     * @return Collection<int, array{currency: string, spend: float, clicks: int, leads: int, qualified: int, cpl: ?float, cpql: ?float}>
     */
    public function totals(Collection $campaigns): Collection
    {
        return $campaigns
            ->groupBy('currency')
            ->map(function (Collection $rows, string $currency): array {
                $spend = round((float) $rows->sum('spend'), 2);
                $leads = (int) $rows->sum('leads');
                $qualified = (int) $rows->sum('qualified');

                return [
                    'currency' => $currency,
                    'spend' => $spend,
                    'clicks' => (int) $rows->sum('clicks'),
                    'leads' => $leads,
                    'qualified' => $qualified,
                    'cpl' => $leads > 0 ? round($spend / $leads, 2) : null,
                    'cpql' => $qualified > 0 ? round($spend / $qualified, 2) : null,
                ];
            })
            ->values();
    }

    /**
     * Leads and qualified leads per campaign row key.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, array{0: int, 1: int}>
     */
    private function leadsByCampaign(array $rows, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $byId = [];
        $byName = [];

        foreach ($rows as $key => $row) {
            if (filled($row['campaign_id'])) {
                $byId[$row['workspace_id']][mb_strtolower((string) $row['campaign_id'])] ??= $key;
            }

            if ($row['campaign'] !== '—') {
                $byName[$row['workspace_id']][mb_strtolower((string) $row['campaign'])] ??= $key;
            }
        }

        if ($byId === [] && $byName === []) {
            return [];
        }

        $timezone = TenantContext::organization()?->timezone ?? (string) config('app.timezone');
        $start = CarbonImmutable::parse($from->toDateString(), $timezone)->startOfDay()->utc();
        $end = CarbonImmutable::parse($until->toDateString(), $timezone)->endOfDay()->utc();
        $counts = [];

        $leads = Lead::query()
            ->select(['id', 'workspace_id', 'lms_milestone'])
            ->whereIn('workspace_id', array_unique([...array_keys($byId), ...array_keys($byName)]))
            ->whereBetween('received_at', [$start, $end])
            ->with(['submissions' => fn ($query) => $query->select(['id', 'lead_id'])->orderBy('id')->with('attribution:id,lead_submission_id,campaign_id,campaign_name,utm_campaign')])
            ->lazyById(500);

        foreach ($leads as $lead) {
            /** @var Lead $lead */
            $attribution = $lead->submissions->first()?->attribution;

            if ($attribution === null) {
                continue;
            }

            $ids = $byId[$lead->workspace_id] ?? [];
            $names = $byName[$lead->workspace_id] ?? [];
            $utm = mb_strtolower(trim((string) $attribution->utm_campaign));
            $key = match (true) {
                filled($attribution->campaign_id) && isset($ids[mb_strtolower((string) $attribution->campaign_id)]) => $ids[mb_strtolower((string) $attribution->campaign_id)],
                $utm !== '' && isset($ids[$utm]) => $ids[$utm],
                $utm !== '' && isset($names[$utm]) => $names[$utm],
                filled($attribution->campaign_name) && isset($names[mb_strtolower(trim((string) $attribution->campaign_name))]) => $names[mb_strtolower(trim((string) $attribution->campaign_name))],
                default => null,
            };

            if ($key === null) {
                continue;
            }

            $counts[$key] ??= [0, 0];
            $counts[$key][0]++;

            if (($lead->lms_milestone?->rank() ?? 0) >= LmsMilestone::Qualified->rank()) {
                $counts[$key][1]++;
            }
        }

        return $counts;
    }
}
