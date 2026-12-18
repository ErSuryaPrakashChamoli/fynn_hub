<?php

namespace App\Services\Reports;

use App\Enums\LeadChannel;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * The date range (whole days, inclusive, in the organization's timezone)
 * a report or dashboard covers, and the leads it is narrowed to: by
 * source, product, client, cross-channel campaign, platform (the channel a
 * lead came through) and the LMS team of the employee holding it. Times
 * are stored in UTC: queries take the range from between().
 */
final readonly class ReportFilters
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $until,
        public ?int $sourceId = null,
        public ?int $productId = null,
        public ?int $workspaceId = null,
        public ?int $campaignId = null,
        public ?string $channel = null,
        public ?string $team = null,
    ) {}

    /**
     * Built from the dashboard or reports filter form. Defaults to the last
     * 30 days.
     *
     * @param  array<string, mixed>|null  $filters
     */
    public static function fromArray(?array $filters, ?string $timezone = null): self
    {
        $timezone ??= TenantContext::timezone();
        $until = filled($filters['endDate'] ?? null) ? self::day($filters['endDate'], $timezone) : CarbonImmutable::today($timezone);
        $from = filled($filters['startDate'] ?? null) ? self::day($filters['startDate'], $timezone) : $until->subDays(29);

        if ($from->greaterThan($until)) {
            [$from, $until] = [$until, $from];
        }

        return new self(
            $from->startOfDay(),
            $until->endOfDay(),
            filled($filters['sourceId'] ?? null) ? (int) $filters['sourceId'] : null,
            filled($filters['productId'] ?? null) ? (int) $filters['productId'] : null,
            filled($filters['workspaceId'] ?? null) ? (int) $filters['workspaceId'] : null,
            filled($filters['campaignId'] ?? null) ? (int) $filters['campaignId'] : null,
            is_string($filters['channel'] ?? null) ? LeadChannel::tryFrom($filters['channel'])?->value : null,
            is_string($filters['team'] ?? null) && trim($filters['team']) !== '' ? mb_substr(trim($filters['team']), 0, 100) : null,
        );
    }

    /**
     * Today, in the organization's timezone.
     */
    public static function today(?int $sourceId = null, ?int $productId = null, ?int $workspaceId = null): self
    {
        $today = CarbonImmutable::today(TenantContext::timezone());

        return new self($today, $today->endOfDay(), $sourceId, $productId, $workspaceId);
    }

    /**
     * Today in the organization's timezone, narrowed as these filters are.
     */
    public function forToday(): self
    {
        $today = CarbonImmutable::today(TenantContext::timezone());

        return new self($today, $today->endOfDay(), $this->sourceId, $this->productId, $this->workspaceId, $this->campaignId, $this->channel, $this->team);
    }

    /**
     * Whether the leads are narrowed beyond the date range.
     */
    public function narrowsLeads(): bool
    {
        return array_filter(array_diff_key($this->toArray(), ['from' => true, 'until' => true]), fn (mixed $value): bool => $value !== null) !== [];
    }

    /**
     * The range as UTC times, for queries.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function between(): array
    {
        return [$this->from->utc(), $this->until->utc()];
    }

    /**
     * @return array{from: string, until: string, source_id: ?int, product_id: ?int, workspace_id: ?int, campaign_id: ?int, channel: ?string, team: ?string}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'until' => $this->until->toDateString(),
            'source_id' => $this->sourceId,
            'product_id' => $this->productId,
            'workspace_id' => $this->workspaceId,
            'campaign_id' => $this->campaignId,
            'channel' => $this->channel,
            'team' => $this->team,
        ];
    }

    /**
     * The calendar day a filter names, whatever time it carries.
     */
    private static function day(mixed $value, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse(substr((string) $value, 0, 10), $timezone);
    }
}
