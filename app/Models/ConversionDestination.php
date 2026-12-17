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
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where one client's lead progress is reported as conversions: a GA4
 * property (measurement ID and API secret), a Meta dataset (its ID and an
 * access token) or a Google Ads account (its customer ID, sent through a
 * connected Google account, optionally signing in through a manager
 * account). The secret is encrypted and never shown again. `stages` maps
 * each stage sent to the event name, or for Google Ads the conversion
 * action ID, the platform receives.
 */
#[Fillable(['organization_id', 'workspace_id', 'platform', 'account_id', 'secret', 'google_connection_id', 'login_account_id', 'test_event_code', 'stages', 'send_values', 'is_active', 'checked_at', 'last_error', 'created_by_user_id'])]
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
     * @return BelongsTo<GoogleConnection, $this>
     */
    public function googleConnection(): BelongsTo
    {
        return $this->belongsTo(GoogleConnection::class);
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
        $account = $this->platform === ConversionPlatform::GoogleAds && preg_match('/^\d{10}$/', $this->account_id) === 1
            ? substr($this->account_id, 0, 3).'-'.substr($this->account_id, 3, 3).'-'.substr($this->account_id, 6)
            : $this->account_id;

        return $this->platform->getLabel().' '.$account;
    }
}
