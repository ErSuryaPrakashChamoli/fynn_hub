<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ReportDimension;
use App\Enums\ReportMetric;
use App\Services\Reports\ReportFilters;
use Database\Factories\CustomReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A saved report of the organization's leads, grouped by one or two
 * dimensions, with the metrics chosen. `filters` narrows the leads with
 * the dashboard's filter keys (sourceId, productId, workspaceId,
 * campaignId, channel, team); the date range is chosen when it is run.
 */
#[Fillable(['organization_id', 'name', 'dimension', 'second_dimension', 'metrics', 'filters', 'created_by_user_id'])]
class CustomReport extends Model
{
    /** @use HasFactory<CustomReportFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * The filters a custom report keeps.
     *
     * @var list<string>
     */
    public const array FilterKeys = ['sourceId', 'productId', 'workspaceId', 'campaignId', 'channel', 'team'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dimension' => ReportDimension::class,
            'second_dimension' => ReportDimension::class,
            'metrics' => 'array',
            'filters' => 'array',
        ];
    }

    /**
     * The dimensions it groups by, the first one first.
     *
     * @return list<ReportDimension>
     */
    public function dimensionList(): array
    {
        return array_values(array_filter([$this->dimension, $this->second_dimension]));
    }

    /**
     * The metrics it shows, in their standard order; stored values that
     * are not a metric are left out.
     *
     * @return list<ReportMetric>
     */
    public function metricList(): array
    {
        return array_values(array_filter(ReportMetric::cases(), fn (ReportMetric $metric): bool => in_array($metric->value, (array) $this->metrics, true)));
    }

    /**
     * Its filters over whole days of the organization's timezone (the last
     * 30 days when no dates are given).
     */
    public function reportFilters(?string $startDate = null, ?string $endDate = null): ReportFilters
    {
        return ReportFilters::fromArray([
            ...array_intersect_key((array) $this->filters, array_flip(self::FilterKeys)),
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    /**
     * @return HasMany<ReportSchedule, $this>
     */
    public function schedules(): HasMany
    {
        return $this->hasMany(ReportSchedule::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
