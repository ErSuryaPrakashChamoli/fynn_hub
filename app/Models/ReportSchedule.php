<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use Database\Factories\ReportScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A report emailed to chosen team members every day, week or month. Each
 * recipient gets the figures they could see on the Reports page. A custom
 * report is sent with its own filters.
 */
#[Fillable(['organization_id', 'name', 'report', 'custom_report_id', 'format', 'frequency', 'weekday', 'send_hour', 'lead_source_id', 'loan_product_id', 'recipient_user_ids', 'is_active', 'next_run_at', 'created_by_user_id'])]
class ReportSchedule extends Model
{
    /** @use HasFactory<ReportScheduleFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'report' => ReportType::class,
            'format' => ReportFormat::class,
            'frequency' => ReportFrequency::class,
            'weekday' => 'integer',
            'send_hour' => 'integer',
            'recipient_user_ids' => 'array',
            'is_active' => 'boolean',
            'next_run_at' => 'datetime',
            'last_sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return BelongsTo<LoanProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(LoanProduct::class, 'loan_product_id');
    }

    /**
     * @return BelongsTo<CustomReport, $this>
     */
    public function customReport(): BelongsTo
    {
        return $this->belongsTo(CustomReport::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
