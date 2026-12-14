<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;

/**
 * The date range (inclusive, in the application timezone), source and
 * product a report or dashboard covers.
 */
final readonly class ReportFilters
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $until,
        public ?int $sourceId = null,
        public ?int $productId = null,
    ) {}

    /**
     * Built from the dashboard or reports filter form. Defaults to the last
     * 30 days.
     *
     * @param  array<string, mixed>|null  $filters
     */
    public static function fromArray(?array $filters): self
    {
        $until = filled($filters['endDate'] ?? null) ? CarbonImmutable::parse($filters['endDate']) : CarbonImmutable::today();
        $from = filled($filters['startDate'] ?? null) ? CarbonImmutable::parse($filters['startDate']) : $until->subDays(29);

        if ($from->greaterThan($until)) {
            [$from, $until] = [$until, $from];
        }

        return new self(
            $from->startOfDay(),
            $until->endOfDay(),
            filled($filters['sourceId'] ?? null) ? (int) $filters['sourceId'] : null,
            filled($filters['productId'] ?? null) ? (int) $filters['productId'] : null,
        );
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
        ];
    }
}
