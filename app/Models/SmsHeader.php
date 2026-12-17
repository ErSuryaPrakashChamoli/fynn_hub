<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\SmsCategory;
use Database\Factories\SmsHeaderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sender ID registered on DLT for one category of message.
 */
#[Fillable(['organization_id', 'workspace_id', 'dlt_entity_id', 'header', 'category', 'is_active'])]
class SmsHeader extends Model
{
    /** @use HasFactory<SmsHeaderFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * Headers are written in capitals and belong to their entity's client.
     */
    protected static function booted(): void
    {
        static::saving(function (SmsHeader $header): void {
            $header->header = mb_strtoupper(trim((string) $header->header));
            $header->workspace_id ??= $header->entity?->workspace_id;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => SmsCategory::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<DltEntity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(DltEntity::class, 'dlt_entity_id');
    }

    /**
     * @return HasMany<MessageTemplate, $this>
     */
    public function templates(): HasMany
    {
        return $this->hasMany(MessageTemplate::class);
    }
}
