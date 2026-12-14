<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\ClientContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A person at a client the agency works with: decision makers, approvers,
 * report recipients. Email and phone are encrypted and kept out of the
 * audit trail.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'designation', 'email', 'phone', 'is_primary', 'receives_reports', 'notes'])]
#[Hidden(['email', 'phone'])]
class ClientContact extends Model
{
    /** @use HasFactory<ClientContactFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'phone' => 'encrypted',
            'is_primary' => 'boolean',
            'receives_reports' => 'boolean',
        ];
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
