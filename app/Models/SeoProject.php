<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\PageSpeedStrategy;
use App\Enums\SeoAuditFrequency;
use App\Enums\SeoSpeedCheckStatus;
use Database\Factories\SeoProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A client's website tracked for search: `domain` is its host name;
 * `start_url` is where site audits and speed checks begin; audits also run
 * by themselves weekly or monthly when `audit_frequency` says so.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'domain', 'start_url', 'audit_frequency', 'is_active', 'created_by_user_id'])]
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
            'audit_frequency' => SeoAuditFrequency::class,
            'search_console_imported_at' => 'datetime',
        ];
    }

    /**
     * The Google account its Search Console figures are imported through.
     *
     * @return BelongsTo<GoogleConnection, $this>
     */
    public function googleConnection(): BelongsTo
    {
        return $this->belongsTo(GoogleConnection::class);
    }

    /**
     * @return HasMany<SearchConsoleDay, $this>
     */
    public function searchConsoleDays(): HasMany
    {
        return $this->hasMany(SearchConsoleDay::class);
    }

    /**
     * @return HasMany<SearchConsoleRow, $this>
     */
    public function searchConsoleRows(): HasMany
    {
        return $this->hasMany(SearchConsoleRow::class);
    }

    public function importsSearchConsole(): bool
    {
        return $this->google_connection_id !== null && filled($this->search_console_site);
    }

    /**
     * Whether its keywords are looked up daily by the rank-check provider.
     */
    public function checksRankings(): bool
    {
        return filled($this->rank_location) && filled($this->rank_language);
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
     * @return HasMany<SeoCompetitor, $this>
     */
    public function competitors(): HasMany
    {
        return $this->hasMany(SeoCompetitor::class);
    }

    /**
     * @return HasMany<SeoSpeedCheck, $this>
     */
    public function speedChecks(): HasMany
    {
        return $this->hasMany(SeoSpeedCheck::class);
    }

    /**
     * The latest speed check on mobile or desktop, or the latest one in a
     * status.
     */
    public function latestSpeedCheck(PageSpeedStrategy $strategy, ?SeoSpeedCheckStatus $status = null): ?SeoSpeedCheck
    {
        return $this->speedChecks()
            ->where('strategy', $strategy)
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->first();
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
