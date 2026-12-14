<?php

namespace App\Events;

use App\Models\Lead;
use App\Models\LeadStatusChange;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A lead's intake, distribution or LMS status changed. Listeners may notify
 * other systems (for example the website status push).
 */
class LeadStatusChanged
{
    use Dispatchable;

    public function __construct(
        public Lead $lead,
        public LeadStatusChange $change,
    ) {}
}
