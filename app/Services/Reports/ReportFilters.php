<?php

namespace App\Services\Reports;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * The date range (whole days, inclusive, in the organization's timezone),
 * source and product a report or dashboard covers. Times are stored in
 * UTC: queries take the range from between().
 */
final readonly class ReportFilters
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $until,
        public ?int $sourceId = null,
        public ?int $productId = null,
        public ?int $workspaceId = null,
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
     * The range as UTC times, for queries.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function between(): array
    {
        return [$this->from->utc(), $this->until->utc()];
    }

    /**
     * @return array{from: string, until: string, source_id: ?int, product_id: ?int}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'until' => $this->until->toDateString(),
            'source_id' => $this->sourceId,
            'product_id' => $this->productId,
            'workspace_id' => $this->workspaceId,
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
