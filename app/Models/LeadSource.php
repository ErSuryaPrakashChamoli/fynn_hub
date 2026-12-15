<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\LeadChannel;
use App\Enums\SourceDriver;
use Database\Factories\LeadSourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

/**
 * A channel leads arrive through (website, Facebook, a DSA partner...).
 * `settings` holds source-specific rules, for example the website form types
 * that are distributed to the LMS.
 */
#[Fillable(['workspace_id', 'code', 'name', 'channel', 'driver', 'is_active', 'distribute_to_lms', 'settings', 'description', 'last_lead_at'])]
class LeadSource extends Model
{
    /** @use HasFactory<LeadSourceFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    public const string Website = 'website';

    public const string Facebook = 'facebook';

    public const string Instagram = 'instagram';

    public const string PartnerApi = 'partner_api';

    public const string ManualImport = 'manual_import';

    public const string Direct = 'direct';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => LeadChannel::class,
            'driver' => SourceDriver::class,
            'is_active' => 'boolean',
            'distribute_to_lms' => 'boolean',
            'settings' => 'array',
            'last_lead_at' => 'datetime',
        ];
    }

    public static function findByCode(string $code): ?self
    {
        return static::query()->where('code', $code)->first();
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->settings ?? [], $key, $default);
    }

    /**
     * @return HasMany<Lead, $this>
     */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /**
     * @return HasMany<SourceFieldMapping, $this>
     */
    public function fieldMappings(): HasMany
    {
        return $this->hasMany(SourceFieldMapping::class);
    }

    /**
     * @return HasMany<ApiClient, $this>
     */
    public function apiClients(): HasMany
    {
        return $this->hasMany(ApiClient::class);
    }

    /**
     * @return HasMany<InboundMessage, $this>
     */
    public function inboundMessages(): HasMany
    {
        return $this->hasMany(InboundMessage::class);
    }
}
