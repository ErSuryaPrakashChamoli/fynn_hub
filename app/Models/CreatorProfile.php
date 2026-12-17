<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\CreatorPlatform;
use Database\Factories\CreatorProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Another profile of a creator beyond the main one on the creator: a
 * second platform or a second account (`handle` without "@", lower case).
 */
#[Fillable(['organization_id', 'creator_id', 'platform', 'handle', 'profile_url', 'followers'])]
class CreatorProfile extends Model
{
    /** @use HasFactory<CreatorProfileFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => CreatorPlatform::class,
            'followers' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Creator, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Creator::class);
    }

    /**
     * The audit trail names a profile by its platform and handle.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => $this->platform->getLabel().' @'.$this->handle);
    }
}
