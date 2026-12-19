<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The figures a custom report may show, all about the leads it groups: how
 * many, how far the LMS reports they got, the amounts and quality. Rates
 * are a share of the group's leads.
 */
enum ReportMetric: string implements HasLabel
{
    case Leads = 'leads';
    case AcceptedByLms = 'accepted_by_lms';
    case RejectedInReview = 'rejected_in_review';
    case Qualified = 'qualified';
    case Approved = 'approved';
    case Disbursed = 'disbursed';
    case Lost = 'lost';
    case ApprovedAmount = 'approved_amount';
    case DisbursedAmount = 'disbursed_amount';
    case AverageQualityScore = 'average_quality_score';
    case QualifiedRate = 'qualified_rate';
    case DisbursalRate = 'disbursal_rate';

    public function getLabel(): string
    {
        return match ($this) {
            self::Leads => 'Leads',
            self::AcceptedByLms => 'Accepted by LMS',
            self::RejectedInReview => 'Rejected in review',
            self::Qualified => 'Qualified or later',
            self::Approved => 'Approved or later',
            self::Disbursed => 'Disbursed',
            self::Lost => 'Not interested / not eligible',
            self::ApprovedAmount => 'Amount approved',
            self::DisbursedAmount => 'Amount disbursed',
            self::AverageQualityScore => 'Average quality score',
            self::QualifiedRate => 'Qualified rate %',
            self::DisbursalRate => 'Disbursal rate %',
        };
    }

    /**
     * A value as shown on screen: amounts in the currency given, rates as
     * percentages, nothing as a dash.
     */
    public function format(int|float|null $value, string $currency): string
    {
        return match (true) {
            $value === null => '—',
            $this->isAmount() => $currency.' '.number_format((float) $value, 2),
            $this === self::AverageQualityScore => number_format((float) $value, 1),
            $this->isRate() => number_format((float) $value, 1).'%',
            default => number_format((float) $value),
        };
    }

    public function isAmount(): bool
    {
        return $this === self::ApprovedAmount || $this === self::DisbursedAmount;
    }

    public function isRate(): bool
    {
        return in_array($this, [self::AverageQualityScore, self::QualifiedRate, self::DisbursalRate], true);
    }
}
