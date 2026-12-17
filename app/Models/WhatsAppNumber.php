<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\WhatsAppNumberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A client's WhatsApp Business phone number on Meta's Cloud API, with the
 * access token that sends for it (encrypted, never shown again) and what
 * Meta last reported about it. A client sends from its one active number.
 */
#[Table('whatsapp_numbers')]
#[Fillable(['organization_id', 'workspace_id', 'phone_number_id', 'business_account_id', 'display_phone_number', 'verified_name', 'access_token', 'quality_rating', 'connection_status', 'checked_at', 'last_error', 'is_active', 'created_by_user_id'])]
#[Hidden(['access_token'])]
class WhatsAppNumber extends Model
{
    /** @use HasFactory<WhatsAppNumberFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'checked_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /**
     * The number as people see it, or its ID until Meta has been asked.
     */
    public function label(): string
    {
        return trim(($this->display_phone_number ?? $this->phone_number_id).($this->verified_name !== null ? " ({$this->verified_name})" : ''));
    }
}
