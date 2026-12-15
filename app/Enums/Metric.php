<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * The figures on dashboards and reports: what each one counts, how it is
 * worked out and where its data comes from. Reports use these names; the
 * Metric definitions page lists them with how fresh their data is.
 */
enum Metric: string implements HasDescription, HasLabel
{
    case Received = 'received';
    case Repeated = 'repeated';
    case NotDistributable = 'not_distributable';
    case HeldForReview = 'held_for_review';
    case Delivered = 'delivered';
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Failed = 'failed';
    case DuplicateInLms = 'duplicate_in_lms';
    case DeliverySuccessRate = 'delivery_success_rate';
    case AverageAttempts = 'average_attempts';
    case Assigned = 'assigned';
    case Processing = 'processing';
    case Approved = 'approved';
    case Disbursed = 'disbursed';
    case DisbursedAmount = 'disbursed_amount';
    case AverageScore = 'average_score';
    case RejectedInReview = 'rejected_in_review';
    case Qualified = 'qualified';
    case Lost = 'lost';
    case AttributionCredit = 'attribution_credit';
    case Spend = 'spend';
    case PlatformLeads = 'platform_leads';
    case ClickThroughRate = 'ctr';
    case CostPerClick = 'cpc';
    case CostPerLead = 'cpl';
    case CostPerQualifiedLead = 'cpql';
    case Visitors = 'visitors';
    case Sessions = 'sessions';
    case FormAbandonment = 'form_abandonment';
    case FunnelConversion = 'funnel_conversion';
    case ExperimentResult = 'experiment_result';

    public function getLabel(): string
    {
        return match ($this) {
            self::Received => 'Leads received',
            self::Repeated => 'With repeat submissions',
            self::NotDistributable => 'Not distributable',
            self::HeldForReview => 'Held for review',
            self::Delivered => 'Accepted by LMS',
            self::Pending => 'Pending delivery',
            self::Rejected => 'Rejected by LMS',
            self::Failed => 'Delivery failed',
            self::DuplicateInLms => 'Already in LMS',
            self::DeliverySuccessRate => 'Delivery success rate',
            self::AverageAttempts => 'Average attempts',
            self::Assigned => 'Assigned or later',
            self::Processing => 'Under processing',
            self::Approved => 'Approved',
            self::Disbursed => 'Disbursed',
            self::DisbursedAmount => 'Disbursed amount',
            self::AverageScore => 'Average quality score',
            self::RejectedInReview => 'Rejected in review',
            self::Qualified => 'Qualified or later',
            self::Lost => 'Not interested / not eligible',
            self::AttributionCredit => 'Attribution credit',
            self::Spend => 'Spend',
            self::PlatformLeads => 'Leads (platform)',
            self::ClickThroughRate => 'CTR',
            self::CostPerClick => 'CPC',
            self::CostPerLead => 'CPL',
            self::CostPerQualifiedLead => 'CPQL',
            self::Visitors => 'Visitors',
            self::Sessions => 'Sessions',
            self::FormAbandonment => 'Form abandonment rate',
            self::FunnelConversion => 'Funnel step rate',
            self::ExperimentResult => 'Experiment result',
        };
    }

    /**
     * What the figure counts and how it is worked out.
     */
    public function getDescription(): string
    {
        return match ($this) {
            self::Received => 'Leads first received in the period, by the day in the organisation\'s timezone. A repeat enquiry by the same person for the same product within the duplicate window (30 days unless changed) is added to the open lead, not counted again.',
            self::Repeated => 'Leads received in the period that the person submitted more than once, from any source.',
            self::NotDistributable => 'Leads received in the period that are not sent to the LMS: their source or form type is not distributed, the mobile number or name is missing, the person refused contact, or a reviewer rejected them.',
            self::HeldForReview => 'Leads received in the period waiting for a reviewer before they can be sent to the LMS.',
            self::Delivered => 'Leads received in the period that the LMS accepted.',
            self::Pending => 'Leads received in the period still being sent to the LMS (queued or waiting to retry).',
            self::Rejected => 'Leads received in the period that the LMS refused.',
            self::Failed => 'Leads received in the period whose delivery gave up: the LMS did not accept them within the retry period.',
            self::DuplicateInLms => 'Leads received in the period that the LMS already held for that customer.',
            self::DeliverySuccessRate => 'Of the deliveries queued in the period, per destination, the share accepted or found already in the LMS.',
            self::AverageAttempts => 'Attempts made per delivery queued in the period, per destination.',
            self::Assigned => 'Leads received in the period that the LMS assigned to someone, or that went further.',
            self::Processing => 'Leads received in the period now at the application or in-process step.',
            self::Approved => 'Leads received in the period that were approved, or approved and disbursed.',
            self::Disbursed => 'Leads received in the period that were disbursed.',
            self::DisbursedAmount => 'The amounts disbursed on leads received in the period, as the LMS (or the team, for leads no LMS holds) reported them.',
            self::AverageScore => 'The quality score FynnHub gives a lead when it arrives (0–100, from how reachable the person is and how complete the enquiry is), averaged over the scored leads received in the period. Bands: high 70–100, medium 40–69, low 0–39.',
            self::RejectedInReview => 'Share of the leads received in the period that a reviewer rejected.',
            self::Qualified => 'Share of the leads received in the period that reached the qualified step in the LMS, or a later one.',
            self::Lost => 'Share of the leads received in the period that the LMS closed as not interested or not eligible.',
            self::AttributionCredit => 'Each lead received in the period gives one unit of credit, shared between its submissions, oldest first: all to the first (first touch), all to the last (last touch), equally (linear), or 40% to the first, 40% to the last and 20% shared by those between (position based). Qualified, approved, disbursed and the disbursed amount are shared the same way.',
            self::Spend => 'Ad spend in the period, by the ad platform\'s day. Amounts in different currencies are never added together.',
            self::PlatformLeads => 'Leads the ad platform reported for the campaign, to compare with the leads FynnHub received from it.',
            self::ClickThroughRate => 'Clicks as a share of impressions.',
            self::CostPerClick => 'Spend divided by clicks.',
            self::CostPerLead => 'Spend divided by the leads FynnHub received from the campaign in the period. A lead counts for the campaign of the submission that created it: by the lead form\'s campaign ID, or a UTM campaign equal to the campaign\'s ID or name.',
            self::CostPerQualifiedLead => 'Spend divided by the campaign\'s leads (as for CPL) that reached the qualified step in the LMS.',
            self::Visitors => 'Different browsers seen in the period, by the anonymous ID the snippet keeps in the browser.',
            self::Sessions => 'Visits in the period; a visit ends after 30 minutes without activity.',
            self::FormAbandonment => 'Of the visits that started filling a form, the share that did not send it.',
            self::FunnelConversion => 'Visitors reaching each step of a funnel, counted only after they reached the step before it, as a share of the previous step and of the first.',
            self::ExperimentResult => 'Per variant, the visitors who saw it and then reached the goal. Each variant is compared with the first (the control) by a two-sided two-proportion z-test, and called significant only below the configured p-value (0.05 unless changed) with enough visitors in both variants (100 unless changed).',
        };
    }

    public function source(): DataSource
    {
        return match ($this) {
            self::Received, self::Repeated, self::NotDistributable, self::HeldForReview, self::AverageScore, self::RejectedInReview, self::AttributionCredit => DataSource::Leads,
            self::Delivered, self::Pending, self::Rejected, self::Failed, self::DuplicateInLms, self::DeliverySuccessRate, self::AverageAttempts => DataSource::LmsDeliveries,
            self::Assigned, self::Processing, self::Approved, self::Disbursed, self::DisbursedAmount, self::Qualified, self::Lost => DataSource::LmsProgress,
            self::Spend, self::PlatformLeads, self::ClickThroughRate, self::CostPerClick, self::CostPerLead, self::CostPerQualifiedLead => DataSource::AdSpend,
            self::Visitors, self::Sessions, self::FormAbandonment, self::FunnelConversion, self::ExperimentResult => DataSource::Website,
        };
    }

    /**
     * The heading the metric is listed under.
     */
    public function area(): string
    {
        return match ($this) {
            self::Received, self::Repeated, self::NotDistributable, self::HeldForReview => 'Leads',
            self::Delivered, self::Pending, self::Rejected, self::Failed, self::DuplicateInLms, self::DeliverySuccessRate, self::AverageAttempts => 'Delivery to the LMS',
            self::Assigned, self::Processing, self::Approved, self::Disbursed, self::DisbursedAmount => 'LMS progress',
            self::AverageScore, self::RejectedInReview, self::Qualified, self::Lost => 'Lead quality',
            self::AttributionCredit => 'Attribution',
            self::Spend, self::PlatformLeads, self::ClickThroughRate, self::CostPerClick, self::CostPerLead, self::CostPerQualifiedLead => 'Advertising',
            self::Visitors, self::Sessions, self::FormAbandonment, self::FunnelConversion, self::ExperimentResult => 'Website',
        };
    }
}
