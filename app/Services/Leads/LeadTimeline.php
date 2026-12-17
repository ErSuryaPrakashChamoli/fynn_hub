<?php

namespace App\Services\Leads;

use App\Enums\StatusHistoryKind;
use App\Events\LeadStatusChanged;
use App\Models\Lead;
use App\Models\LeadStatusChange;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

/**
 * Writes a lead's status history, adds it to the changes feed and announces
 * the change. The time a change happened is stored in the application's
 * time zone whatever zone it is given in: Eloquent would otherwise keep
 * the given wall-clock time as if it were that zone.
 */
class LeadTimeline
{
    public function record(
        Lead $lead,
        StatusHistoryKind $kind,
        string $label,
        ?string $from = null,
        ?string $to = null,
        ?string $description = null,
        ?string $lmsEventId = null,
        ?CarbonInterface $occurredAt = null,
        ?User $user = null,
    ): LeadStatusChange {
        $change = $lead->statusChanges()->create([
            'kind' => $kind,
            'from_value' => $from,
            'to_value' => $to,
            'label' => $label,
            'description' => $description,
            'lms_event_id' => $lmsEventId,
            'user_id' => $user?->getKey() ?? Auth::id(),
            'occurred_at' => $occurredAt === null ? now() : CarbonImmutable::instance($occurredAt)->setTimezone((string) config('app.timezone')),
        ]);

        $lead->recordUpdate($kind->value);

        LeadStatusChanged::dispatch($lead, $change);

        return $change;
    }
}
