<?php

namespace Database\Seeders;

use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Models\LmsStatusMapping;
use Illuminate\Database\Seeder;

/**
 * How FYNN-ON status values translate into FynnHub milestones and outcomes.
 * Values come from the LMS code (follow-up statuses, eligibility, journey,
 * underwriting and disbursal enums). Existing rows are not overwritten.
 */
class LmsStatusMappingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ($this->mappings() as [$field, $value, $label, $milestone, $outcome]) {
            LmsStatusMapping::query()->firstOrCreate(
                ['field' => $field, 'lms_value' => $value],
                ['label' => $label, 'milestone' => $milestone, 'outcome' => $outcome, 'is_active' => true],
            );
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: ?LmsMilestone, 4: ?LmsOutcome}>
     */
    private function mappings(): array
    {
        return [
            ['record_status', 'pending', 'Awaiting review in LMS', null, null],
            ['record_status', 'review', 'Under review in LMS', null, null],
            ['record_status', 'approved', 'Accepted into LMS pipeline', null, null],
            ['record_status', 'rejected', 'Rejected in LMS', null, LmsOutcome::RejectedByLms],

            ['follow_up_status', 'Pending', 'Follow-up pending', null, null],
            ['follow_up_status', 'Call Back', 'Call back requested', LmsMilestone::Contacted, null],
            ['follow_up_status', 'Interested', 'Customer interested', LmsMilestone::Contacted, null],
            ['follow_up_status', 'Bureau Check', 'Bureau check', LmsMilestone::Qualified, null],
            ['follow_up_status', 'Eligible', 'Eligible', LmsMilestone::Qualified, null],
            ['follow_up_status', 'Busy', 'Customer busy', null, null],
            ['follow_up_status', 'No Response', 'No response', null, null],
            ['follow_up_status', 'Not Interested', 'Not interested', LmsMilestone::Contacted, LmsOutcome::NotInterested],
            ['follow_up_status', 'Not Eligible', 'Not eligible', LmsMilestone::Contacted, LmsOutcome::NotEligible],
            ['follow_up_status', 'Eligible for Other Bank', 'Eligible with another lender', LmsMilestone::Qualified, LmsOutcome::NotEligible],
            ['follow_up_status', 'Dropped', 'Dropped', null, LmsOutcome::Dropped],

            // Follow-ups on a customer, which exist only once the lead became one.
            ['follow_up_status', 'Awaiting Low ROI', 'Waiting for a lower interest rate', LmsMilestone::Application, null],
            ['follow_up_status', 'Awaiting PF Waiver', 'Waiting for a processing fee waiver', LmsMilestone::Application, null],
            ['follow_up_status', 'Delay Multifunding', 'Delayed by funding from several lenders', LmsMilestone::Application, null],
            ['follow_up_status', 'Journey Started', 'Loan journey started', LmsMilestone::Application, null],
            ['follow_up_status', 'Converted', 'Converted to a customer', LmsMilestone::Application, null],
            ['follow_up_status', 'Out of Station', 'Customer out of station', LmsMilestone::Application, null],
            ['follow_up_status', 'On Hold', 'On hold', null, LmsOutcome::OnHold],
            ['follow_up_status', 'Lost', 'Lost', null, LmsOutcome::Dropped],

            ['eligibility_status', 'eligible', 'Eligible', LmsMilestone::Qualified, null],
            ['eligibility_status', 'not_eligible', 'Not eligible', null, LmsOutcome::NotEligible],
            ['eligibility_status', 'consent_pending', 'Consent pending', null, null],

            ['journey_status', 'not_started', 'Application created', LmsMilestone::Application, null],
            ['journey_status', 'sfl', 'Sent for login', LmsMilestone::InProcess, null],
            ['journey_status', 'underwriting', 'Underwriting', LmsMilestone::InProcess, null],
            ['journey_status', 'approved', 'Approved', LmsMilestone::Approved, null],
            ['journey_status', 'sanctioned', 'Sanctioned', LmsMilestone::Approved, null],
            ['journey_status', 'not_approved', 'Not approved', null, LmsOutcome::NotApproved],
            ['journey_status', 'carry_forward', 'Carried forward', null, LmsOutcome::CarryForward],
            ['journey_status', 'dropped', 'Dropped', null, LmsOutcome::Dropped],

            ['underwriting_status', 'in_process', 'Underwriting in process', LmsMilestone::InProcess, null],
            ['underwriting_status', 'approved', 'Underwriting approved', LmsMilestone::Approved, null],
            ['underwriting_status', 'rejected', 'Underwriting rejected', null, LmsOutcome::NotApproved],

            ['disbursal_status', 'disbursed', 'Disbursed', LmsMilestone::Disbursed, null],
            ['disbursal_status', 'carry_forward', 'Disbursal carried forward', null, LmsOutcome::CarryForward],
            ['disbursal_status', 'dropped', 'Disbursal dropped', null, LmsOutcome::Dropped],
            ['disbursal_status', 'on_hold', 'Disbursal on hold', null, LmsOutcome::OnHold],
        ];
    }
}
