<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ConversionPlatform;
use App\Enums\ConversionStage;
use Database\Factories\ConversionDestinationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Where one client's lead progress is reported as conversions: a GA4
 * property (measurement ID and API secret) or a Meta dataset (its ID and
 * an access token). The secret is encrypted and never shown again.
 * `stages` maps each stage sent to the event name the platform receives.
 */
#[Fillable(['organization_id', 'workspace_id', 'platform', 'account_id', 'secret', 'test_event_code', 'stages', 'send_values', 'is_active', 'checked_at', 'last_error', 'created_by_user_id'])]
#[Hidden(['secret'])]
class ConversionDestination extends Model
{
    /** @use HasFactory<ConversionDestinationFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => ConversionPlatform::class,
            'secret' => 'encrypted',
            'stages' => 'array',
            'send_values' => 'boolean',
            'is_active' => 'boolean',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * The event name a stage is sent as, or null when it is not sent.
     */
    public function eventFor(ConversionStage $stage): ?string
    {
        $name = $this->stages[$stage->value] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * The prefix of the outbox keys of this destination's conversions.
     */
    public function deliveryKeyPrefix(): string
    {
        return 'conversion:'.$this->getKey().':';
    }

    public function label(): string
    {
        return $this->platform->getLabel().' '.$this->account_id;
    }
}
