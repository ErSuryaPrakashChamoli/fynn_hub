<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\CreatorPlatform;
use Database\Factories\CreatorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A creator (influencer) in the organisation's database: where they publish
 * (`platform` and `handle`, stored without "@"), their audience, and how
 * to reach them. Email and phone are encrypted and kept out of arrays.
 * Shared by every client's campaigns; switched off, never deleted.
 */
#[Fillable(['organization_id', 'name', 'platform', 'handle', 'profile_url', 'followers', 'niche', 'city', 'languages', 'email', 'phone', 'usual_fee', 'notes', 'is_active', 'created_by_user_id'])]
#[Hidden(['email', 'phone'])]
class Creator extends Model
{
    /** @use HasFactory<CreatorFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => CreatorPlatform::class,
            'followers' => 'integer',
            'email' => 'encrypted',
            'phone' => 'encrypted',
            'usual_fee' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<CreatorCollaboration, $this>
     */
    public function collaborations(): HasMany
    {
        return $this->hasMany(CreatorCollaboration::class);
    }

    /**
     * Profiles beyond the main one.
     *
     * @return HasMany<CreatorProfile, $this>
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(CreatorProfile::class);
    }

    /**
     * @return HasMany<CreatorAudienceReport, $this>
     */
    public function audienceReports(): HasMany
    {
        return $this->hasMany(CreatorAudienceReport::class);
    }

    /**
     * The platforms the creator publishes on: the main one first.
     *
     * @return list<CreatorPlatform>
     */
    public function platforms(): array
    {
        return collect([$this->platform])
            ->merge($this->profiles()->pluck('platform'))
            ->unique(fn (CreatorPlatform $platform): string => $platform->value)
            ->values()
            ->all();
    }

    /**
     * A handle as typed, without spaces, a leading "@" or a profile URL's
     * address, lower-cased.
     */
    public static function normaliseHandle(string $value): string
    {
        $value = trim(mb_strtolower($value));

        if (str_contains($value, '://')) {
            $value = trim((string) parse_url($value, PHP_URL_PATH), '/');
        }

        return ltrim((string) preg_replace('/\s+/', '', $value), '@');
    }

    public function maskedEmail(): ?string
    {
        if (blank($this->email) || ! str_contains($this->email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $this->email, 2);

        return Str::substr($local, 0, 2).str_repeat('*', max(3, Str::length($local) - 2)).'@'.$domain;
    }

    public function maskedPhone(): ?string
    {
        return blank($this->phone) ? null : '******'.Str::substr((string) $this->phone, -4);
    }
}
