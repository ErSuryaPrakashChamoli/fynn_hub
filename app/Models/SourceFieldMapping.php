<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Maps a source's field name (a Meta question key, a CSV column...) to a
 * FynnHub canonical field. A mapping with a Meta form applies to that form
 * only and wins over the source-wide mapping.
 */
#[Fillable(['lead_source_id', 'meta_lead_form_id', 'external_field', 'target_field', 'transform'])]
class SourceFieldMapping extends Model
{
    use BelongsToOrganization, RecordsAuditTrail;

    /**
     * The canonical fields a mapping may target.
     *
     * @var array<string, string>
     */
    public const array TargetFields = [
        'name' => 'Full name',
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'mobile' => 'Mobile number',
        'email' => 'Email',
        'city' => 'City',
        'state' => 'State',
        'pincode' => 'Pincode',
        'product' => 'Loan product',
        'amount' => 'Requested amount',
        'employment_type' => 'Employment type',
        'monthly_income' => 'Monthly income',
        'company_name' => 'Company name',
        'business_name' => 'Business name',
        'external_id' => 'External lead ID',
        'submitted_at' => 'Submitted at',
        'message' => 'Message / notes',
        'utm_source' => 'UTM source',
        'utm_medium' => 'UTM medium',
        'utm_campaign' => 'UTM campaign',
        'ignore' => 'Ignore this field',
    ];

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return BelongsTo<MetaLeadForm, $this>
     */
    public function form(): BelongsTo
    {
        return $this->belongsTo(MetaLeadForm::class, 'meta_lead_form_id');
    }
}
