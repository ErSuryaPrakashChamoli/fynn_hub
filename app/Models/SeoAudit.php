<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\SeoAuditStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One crawl of a project's site. `summary`: issue code => pages affected.
 */
#[Fillable(['organization_id', 'seo_project_id', 'status', 'max_pages', 'requested_by_user_id'])]
class SeoAudit extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SeoAuditStatus::class,
            'summary' => 'array',
            'pages_checked' => 'integer',
            'issues_count' => 'integer',
            'score' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SeoProject, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(SeoProject::class, 'seo_project_id');
    }

    /**
     * @return HasMany<SeoAuditPage, $this>
     */
    public function pages(): HasMany
    {
        return $this->hasMany(SeoAuditPage::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }
}
