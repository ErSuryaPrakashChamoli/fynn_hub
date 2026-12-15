<?php

namespace App\Services\Leads;

use App\Enums\StatusHistoryKind;
use App\Events\LeadStatusChanged;
use App\Models\Lead;
use App\Models\LeadStatusChange;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

/**
 * Writes a lead's status history, adds it to the changes feed and announces
 * the change.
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
            'occurred_at' => $occurredAt ?? now(),
        ]);

        $lead->recordUpdate($kind->value);

        LeadStatusChanged::dispatch($lead, $change);

        return $change;
    }
}
