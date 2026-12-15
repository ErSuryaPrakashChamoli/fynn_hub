<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What starts a workflow for a lead.
 */
enum WorkflowTrigger: string implements HasLabel
{
    case LeadReceived = 'lead_received';
    case MilestoneReached = 'milestone_reached';
    case OutcomeRecorded = 'outcome_recorded';

    public function getLabel(): string
    {
        return match ($this) {
            self::LeadReceived => 'A new lead arrives',
            self::MilestoneReached => 'A lead reaches a step',
            self::OutcomeRecorded => 'A lead gets an outcome',
        };
    }
}
