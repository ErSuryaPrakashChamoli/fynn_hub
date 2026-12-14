<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Translates one LMS status value (for example journey_status = sanctioned)
 * into a FynnHub milestone and/or outcome, with a display label.
 */
#[Fillable(['field', 'lms_value', 'label', 'milestone', 'outcome', 'is_active'])]
class LmsStatusMapping extends Model
{
    use BelongsToOrganization, RecordsAuditTrail;

    /**
     * The LMS status fields FynnHub maps.
     *
     * @var array<string, string>
     */
    public const array Fields = [
        'record_status' => 'Customer record status',
        'follow_up_status' => 'Follow-up status',
        'eligibility_status' => 'Eligibility status',
        'journey_status' => 'Journey status',
        'underwriting_status' => 'Underwriting status',
        'disbursal_status' => 'Disbursal status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'milestone' => LmsMilestone::class,
            'outcome' => LmsOutcome::class,
            'is_active' => 'boolean',
        ];
    }
}
