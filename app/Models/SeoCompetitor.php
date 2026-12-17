<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\SeoCompetitorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A site a client competes with in search, by its domain (lower case, no
 * "www."). Its positions come from rank tracker exports of that domain.
 */
#[Fillable(['organization_id', 'workspace_id', 'seo_project_id', 'domain', 'name'])]
class SeoCompetitor extends Model
{
    /** @use HasFactory<SeoCompetitorFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return BelongsTo<SeoProject, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(SeoProject::class, 'seo_project_id');
    }

    /**
     * @return HasMany<SeoCompetitorRanking, $this>
     */
    public function rankings(): HasMany
    {
        return $this->hasMany(SeoCompetitorRanking::class);
    }

    public function label(): string
    {
        return filled($this->name) ? "{$this->name} ({$this->domain})" : $this->domain;
    }
}
