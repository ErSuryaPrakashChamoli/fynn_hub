<?php

namespace App\Models;

use App\Enums\OperatingMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business that asked for an account, with the terms it accepted. It has
 * no organization until the emailed link is used, so it belongs to the
 * platform. Only the SHA-256 hash of its token is stored.
 */
#[Fillable(['email', 'name', 'organization_name', 'operating_mode', 'timezone', 'token_hash', 'terms_accepted_at', 'terms_url', 'privacy_url', 'ip_address', 'expires_at', 'completed_at', 'organization_id'])]
#[Hidden(['token_hash'])]
class Signup extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'operating_mode' => OperatingMode::class,
            'terms_accepted_at' => 'datetime',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isPending(): bool
    {
        return $this->completed_at === null && $this->expires_at->isFuture();
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
