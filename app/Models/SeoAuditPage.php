<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One page an audit checked. `issues`: [{code, severity, message}].
 */
#[Fillable([
    'organization_id', 'seo_audit_id', 'url', 'status_code', 'redirect_to', 'title', 'meta_description', 'h1_count', 'canonical', 'noindex',
    'word_count', 'images_without_alt', 'structured_data_types', 'internal_links', 'response_ms', 'issues', 'issues_count',
])]
class SeoAuditPage extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'noindex' => 'boolean',
            'issues' => 'array',
            'structured_data_types' => 'array',
            'internal_links' => 'array',
            'status_code' => 'integer',
            'h1_count' => 'integer',
            'word_count' => 'integer',
            'images_without_alt' => 'integer',
            'response_ms' => 'integer',
            'issues_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SeoAudit, $this>
     */
    public function audit(): BelongsTo
    {
        return $this->belongsTo(SeoAudit::class, 'seo_audit_id');
    }
}
