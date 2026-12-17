<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Support\Tenancy\OrganizationScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An emailed invitation to join an organization with a given role. Only the
 * SHA-256 hash of its token is stored.
 */
#[Fillable(['organization_id', 'email', 'role', 'custom_role_id', 'workspace_access', 'workspace_ids', 'token_hash', 'invited_by', 'expires_at', 'accepted_at', 'accepted_by', 'revoked_at'])]
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'workspace_access' => WorkspaceAccess::class,
            'workspace_ids' => 'array',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->accepted_at !== null => 'Accepted',
            $this->revoked_at !== null => 'Revoked',
            $this->expires_at->isPast() => 'Expired',
            default => 'Pending',
        };
    }

    /**
     * The role offered, by its name for an organization's own role.
     */
    public function roleLabel(): string
    {
        return $this->role === UserRole::Custom ? ($this->customRole?->name ?? 'Custom role') : $this->role->getLabel();
    }

    /**
     * @return BelongsTo<CustomRole, $this>
     */
    public function customRole(): BelongsTo
    {
        return $this->belongsTo(CustomRole::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
