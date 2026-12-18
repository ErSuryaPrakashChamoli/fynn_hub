<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ApiAbility;
use App\Enums\ApiClientKind;
use App\Enums\IntegrationType;
use Database\Factories\ApiClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A machine client (the website, the LMS, a partner) with a hashed API key
 * and one or two HMAC signing secrets.
 */
#[Fillable(['workspace_id', 'name', 'kind', 'lead_source_id', 'key_prefix', 'key_hash', 'require_signature', 'allowed_ips', 'is_active', 'last_used_at', 'last_used_ip', 'revoked_at', 'created_by'])]
#[Hidden(['key_hash'])]
class ApiClient extends Model
{
    /** @use HasFactory<ApiClientFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ApiClientKind::class,
            'require_signature' => 'boolean',
            'allowed_ips' => 'array',
            'is_active' => 'boolean',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public static function hashKey(string $plainKey): string
    {
        return hash('sha256', $plainKey);
    }

    public function isUsable(): bool
    {
        return $this->is_active && $this->revoked_at === null;
    }

    public function allows(ApiAbility $ability): bool
    {
        return in_array($ability, $this->kind->abilities(), true);
    }

    public function allowsIp(?string $ip): bool
    {
        $allowed = array_values(array_filter($this->allowed_ips ?? []));

        return $allowed === [] || ($ip !== null && IpUtils::checkIp($ip, $allowed));
    }

    /**
     * Secrets that may currently sign requests (at most two during rotation).
     *
     * @return Collection<int, ApiClientSecret>
     */
    public function activeSecrets(): Collection
    {
        return $this->secrets
            ->filter(fn (ApiClientSecret $secret): bool => $secret->isActive())
            ->values();
    }

    /**
     * @return HasMany<ApiClientSecret, $this>
     */
    public function secrets(): HasMany
    {
        return $this->hasMany(ApiClientSecret::class)->latest('id');
    }

    /**
     * The client (workspace) this key is limited to, if any.
     *
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * Whose LMS calls with this key: the client's it is limited to, when
     * that client has an LMS of its own, otherwise the organization's (0).
     */
    public function lmsScope(): int
    {
        return $this->workspace_id === null ? 0 : IntegrationConnection::scopeOf(IntegrationType::Lms, $this->workspace_id);
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
