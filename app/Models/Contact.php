<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A person, identified by mobile number (or email when there is no mobile).
 * Mobile and email are encrypted at rest; the *_hash columns are keyed HMAC
 * blind indexes used for lookups and duplicate detection.
 */
#[Fillable(['name', 'mobile', 'mobile_hash', 'mobile_last4', 'email', 'email_hash', 'erased_at'])]
#[Hidden(['mobile', 'email', 'mobile_hash', 'email_hash'])]
class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mobile' => 'encrypted',
            'email' => 'encrypted',
            'erased_at' => 'datetime',
        ];
    }

    /**
     * Whether the person's data was erased at their request.
     */
    public function isErased(): bool
    {
        return $this->erased_at !== null;
    }

    public function maskedMobile(): ?string
    {
        return $this->mobile_last4 === null ? null : '******'.$this->mobile_last4;
    }

    public function maskedEmail(): ?string
    {
        if (blank($this->email) || ! str_contains($this->email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $this->email, 2);

        return Str::substr($local, 0, 2).str_repeat('*', max(3, Str::length($local) - 2)).'@'.$domain;
    }

    /**
     * @return HasMany<Lead, $this>
     */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /**
     * @return HasMany<ConsentRecord, $this>
     */
    public function consentRecords(): HasMany
    {
        return $this->hasMany(ConsentRecord::class);
    }
}
