<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Support\Tenancy\WorkspaceScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A connection to an external system: an LMS/CRM or a website's status
 * endpoint. One with a client (workspace) serves only that client's leads;
 * the organization's own serves every client without one. Credentials
 * (`api_key`, `signing_secret`) are encrypted at rest and never shown back
 * in full.
 *
 * Whose connection it is is its scope: 0 for the organization's, otherwise
 * the client's id.
 */
#[Fillable(['organization_id', 'workspace_id', 'type', 'provider', 'name', 'base_url', 'credentials', 'settings', 'is_enabled', 'last_status', 'last_checked_at', 'last_error', 'created_by'])]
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
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * The current organization's own connection of this type.
     */
    public static function forCurrentTenant(IntegrationType $type): ?self
    {
        return self::query()->where('type', $type)->whereNull('workspace_id')->first();
    }

    /**
     * The connection a lead goes through, switched on or not. A client with
     * a connection of its own never falls back to the organization's.
     */
    public static function forLead(IntegrationType $type, Lead $lead): ?self
    {
        $scope = $type === IntegrationType::Lms ? $lead->currentLmsScope() : self::scopeOf($type, $lead->workspace_id);

        return self::query()
            ->where('organization_id', $lead->organization_id)
            ->where('type', $type)
            ->where('workspace_id', $scope === 0 ? null : $scope)
            ->first();
    }

    /**
     * Whose connection of this type serves a client: its own when it has
     * one, otherwise the organization's (0).
     */
    public static function scopeOf(IntegrationType $type, int $workspaceId): int
    {
        return self::query()->where('type', $type)->where('workspace_id', $workspaceId)->exists() ? $workspaceId : 0;
    }

    public function scope(): int
    {
        return (int) $this->workspace_id;
    }

    /**
     * The leads that go through this connection: the same choice as
     * forLead(), for many leads.
     *
     * @return Builder<Lead>
     */
    public function leads(): Builder
    {
        return Lead::query()->withoutGlobalScope(WorkspaceScope::class)->servedBy($this->type, $this->scope());
    }

    /**
     * An alert's key for this connection: a client's has its own, so one
     * client's trouble neither hides nor clears another's.
     */
    public static function alertKey(string $key, ?self $connection): string
    {
        return $connection?->workspace_id === null ? $key : $key.'.client.'.$connection->workspace_id;
    }

    /**
     * An alert's title for this connection, naming the client whose it is.
     */
    public static function alertTitle(string $title, ?self $connection): string
    {
        return $connection?->workspace_id === null ? $title : $title.' ('.$connection->workspace?->name.')';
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
