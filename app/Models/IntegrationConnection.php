<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * One organization's connection to an external system it owns: its LMS/CRM
 * or its website's status endpoint. Credentials (`api_key`,
 * `signing_secret`) are encrypted at rest and never shown back in full.
 */
#[Fillable(['organization_id', 'type', 'provider', 'name', 'base_url', 'credentials', 'settings', 'is_enabled', 'last_status', 'last_checked_at', 'last_error', 'created_by'])]
#[Hidden(['credentials'])]
class IntegrationConnection extends Model
{
    use BelongsToOrganization, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => IntegrationType::class,
            'provider' => IntegrationProvider::class,
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'is_enabled' => 'boolean',
            'last_checked_at' => 'datetime',
        ];
    }

    /**
     * The connection of this type for the current organization.
     */
    public static function forCurrentTenant(IntegrationType $type): ?self
    {
        return self::query()->where('type', $type)->first();
    }

    public function credential(string $key): ?string
    {
        $value = $this->credentials[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }

    /**
     * Whether the connection has everything a call needs (a simulated
     * provider needs nothing).
     */
    public function isComplete(): bool
    {
        if ($this->provider?->isSimulated()) {
            return true;
        }

        return filled($this->base_url) && $this->credential('api_key') !== null && $this->credential('signing_secret') !== null;
    }

    /**
     * Switched on and complete, and never simulated in production.
     */
    public function isUsable(): bool
    {
        if ($this->provider?->isSimulated() && app()->isProduction()) {
            return false;
        }

        return $this->is_enabled && $this->isComplete();
    }
}
