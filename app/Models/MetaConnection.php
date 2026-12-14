<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\MetaConnectionStatus;
use Database\Factories\MetaConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Meta Business (or user) token that can read leads for one or more Pages.
 */
#[Fillable(['name', 'business_id', 'access_token', 'token_type', 'token_expires_at', 'data_access_expires_at', 'scopes', 'status', 'last_checked_at', 'last_error', 'is_active', 'created_by'])]
#[Hidden(['access_token'])]
class MetaConnection extends Model
{
    /** @use HasFactory<MetaConnectionFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'data_access_expires_at' => 'datetime',
            'scopes' => 'array',
            'status' => MetaConnectionStatus::class,
            'last_checked_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<MetaPage, $this>
     */
    public function pages(): HasMany
    {
        return $this->hasMany(MetaPage::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
