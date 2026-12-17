<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\PageSpeedStrategy;
use App\Enums\SeoSpeedCheckStatus;
use Database\Factories\SeoSpeedCheckFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Google PageSpeed Insights check of a page on mobile or desktop: the
 * Lighthouse lab figures, and the Core Web Vitals of real visits when
 * Google has enough of them (`field_scope` page, or origin for the whole
 * site). Times in milliseconds; `checked_at` is when Google ran it.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'seo_project_id', 'url', 'strategy', 'status', 'performance_score', 'lab_lcp_ms', 'lab_cls', 'lab_tbt_ms',
    'lab_fcp_ms', 'lab_speed_index_ms', 'field_scope', 'field_category', 'field_lcp_ms', 'field_inp_ms', 'field_cls', 'error', 'requested_by_user_id',
    'checked_at',
])]
class SeoSpeedCheck extends Model
{
    /** @use HasFactory<SeoSpeedCheckFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'strategy' => PageSpeedStrategy::class,
            'status' => SeoSpeedCheckStatus::class,
            'performance_score' => 'integer',
            'lab_lcp_ms' => 'integer',
            'lab_cls' => 'float',
            'lab_tbt_ms' => 'integer',
            'lab_fcp_ms' => 'integer',
            'lab_speed_index_ms' => 'integer',
            'field_lcp_ms' => 'integer',
            'field_inp_ms' => 'integer',
            'field_cls' => 'float',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SeoProject, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(SeoProject::class, 'seo_project_id');
    }
}
