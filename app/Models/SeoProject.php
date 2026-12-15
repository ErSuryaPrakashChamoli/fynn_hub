<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\SeoProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A client's website tracked for search: `domain` is its host name;
 * `start_url` is where site audits begin.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'domain', 'start_url', 'is_active', 'created_by_user_id'])]
class SeoProject extends Model
{
    /** @use HasFactory<SeoProjectFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<SeoKeyword, $this>
     */
    public function keywords(): HasMany
    {
        return $this->hasMany(SeoKeyword::class);
    }

    /**
     * @return HasMany<SeoAudit, $this>
     */
    public function audits(): HasMany
    {
        return $this->hasMany(SeoAudit::class);
    }

    /**
     * @return HasOne<SeoAudit, $this>
     */
    public function latestAudit(): HasOne
    {
        return $this->hasOne(SeoAudit::class)->latestOfMany();
    }

    /**
     * The host name of a URL or domain as typed, lower-cased, without
     * "www." or a trailing dot.
     */
    public static function normaliseDomain(string $value): string
    {
        $value = trim(mb_strtolower($value));
        $host = parse_url(str_contains($value, '://') ? $value : 'https://'.$value, PHP_URL_HOST) ?: $value;

        return (string) preg_replace('/^www\./', '', rtrim((string) $host, '.'));
    }
}
