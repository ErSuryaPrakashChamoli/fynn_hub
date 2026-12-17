<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\SnippetInstallStatus;
use Database\Factories\WebsiteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A client's website measured by the FLI snippet. `site_key` is public: it
 * names the site in the snippet and is accepted only from the site's own
 * origins (its domain, its subdomains and `allowed_origins`).
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'domain', 'site_key', 'allowed_origins', 'is_active', 'created_by_user_id'])]
class Website extends Model
{
    /** @use HasFactory<WebsiteFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allowed_origins' => 'array',
            'is_active' => 'boolean',
            'last_event_at' => 'datetime',
            'install_status' => SnippetInstallStatus::class,
            'install_checked_at' => 'datetime',
            'ga4_imported_at' => 'datetime',
        ];
    }

    /**
     * The Google account its GA4 figures are imported through.
     *
     * @return BelongsTo<GoogleConnection, $this>
     */
    public function googleConnection(): BelongsTo
    {
        return $this->belongsTo(GoogleConnection::class);
    }

    /**
     * @return HasMany<GoogleAnalyticsDay, $this>
     */
    public function googleAnalyticsDays(): HasMany
    {
        return $this->hasMany(GoogleAnalyticsDay::class);
    }

    public function importsGoogleAnalytics(): bool
    {
        return $this->google_connection_id !== null && filled($this->ga4_property_id);
    }

    /**
     * @return HasMany<WebsiteEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(WebsiteEvent::class);
    }

    /**
     * @return HasMany<WebsiteFunnel, $this>
     */
    public function funnels(): HasMany
    {
        return $this->hasMany(WebsiteFunnel::class);
    }

    /**
     * @return HasMany<WebsiteExperiment, $this>
     */
    public function experiments(): HasMany
    {
        return $this->hasMany(WebsiteExperiment::class);
    }

    public static function newSiteKey(): string
    {
        return 'site_'.Str::random(24);
    }

    /**
     * Whether a browser on this origin may report events: the site's domain
     * or a subdomain of it over HTTPS (HTTP too for localhost), or an origin
     * listed in `allowed_origins`.
     */
    public function allowsOrigin(?string $origin): bool
    {
        $origin = rtrim(mb_strtolower(trim((string) $origin)), '/');
        $parts = parse_url($origin);

        if ($origin === '' || ! isset($parts['scheme'], $parts['host']) || isset($parts['path'])) {
            return false;
        }

        if (in_array($origin, array_map(fn (string $allowed): string => rtrim(mb_strtolower(trim($allowed)), '/'), (array) $this->allowed_origins), true)) {
            return true;
        }

        $host = $parts['host'];

        return $parts['scheme'] === 'https' && ($host === $this->domain || str_ends_with($host, '.'.$this->domain));
    }
}
