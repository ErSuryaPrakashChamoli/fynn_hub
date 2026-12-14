<?php

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\DeliveryTarget;
use App\Enums\DistributionStatus;
use App\Enums\RejectionReason;
use App\Enums\ReviewReason;
use App\Enums\ReviewStatus;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Consent\ConsentStatement;
use App\Services\Intake\IncomingLead;
use App\Services\Intake\LeadIntake;
use App\Services\Leads\LeadReviewer;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * Run a lead through intake, as any source would.
 *
 * @param  array<string, mixed>  $details  IncomingLead arguments
 */
function intakeLead(LeadSource $source, array $details = []): Lead
{
    return app(LeadIntake::class)->ingest(new IncomingLead(...[
        'source' => $source,
        'name' => 'Asha Verma',
        'mobile' => '9876543210',
        'externalId' => fake()->uuid(),
        ...$details,
    ]))->lead->refresh();
}

function lmsDeliveryOf(Lead $lead): bool
{
    return $lead->deliveries()->where('target', DeliveryTarget::Lms)->exists();
}

it('holds every new lead from a source that requires review, and sends it to the LMS once approved', function () {
    $source = LeadSource::factory()->create(['settings' => ['review_new_leads' => true]]);
    $reviewer = User::factory()->create();

    $lead = intakeLead($source);

    expect($lead)
        ->distribution_status->toBe(DistributionStatus::HeldForReview)
        ->review_status->toBe(ReviewStatus::Pending)
        ->review_reason->toBe(ReviewReason::SourceRequiresReview)
        ->and(lmsDeliveryOf($lead))->toBeFalse();

    app(LeadReviewer::class)->approve($lead, $reviewer, 'Known partner customer');

    expect($lead->refresh())
        ->distribution_status->toBe(DistributionStatus::Pending)
        ->review_status->toBe(ReviewStatus::Approved)
        ->reviewed_by_user_id->toBe($reviewer->id)
        ->and(lmsDeliveryOf($lead))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'lead.review_approved')->sole()->user_id)->toBe($reviewer->id);
});

it('holds leads scoring below the organization threshold', function () {
    $this->organization->update(['settings' => ['review' => ['quality_below' => 50]]]);

    $weak = intakeLead(LeadSource::factory()->create());
    $strong = intakeLead(LeadSource::factory()->create(), [
        'mobile' => '9123456789', 'email' => 'ravi@example.com', 'product' => 'personal_loan', 'amount' => 500000.0,
        'monthlyIncome' => 60000.0, 'city' => 'Pune', 'consents' => [],
    ]);

    expect($weak->quality_score)->toBeLessThan(50)
        ->and($weak->review_reason)->toBe(ReviewReason::LowQuality)
        ->and($weak->distribution_status)->toBe(DistributionStatus::HeldForReview)
        ->and($strong->quality_score)->toBeGreaterThanOrEqual(50)
        ->and($strong->review_status)->toBeNull()
        ->and(lmsDeliveryOf($strong))->toBeTrue();
});

it('rejects a lead with a reason, keeps it out of the LMS and does not requeue it on a repeat submission', function () {
    $source = LeadSource::factory()->create(['settings' => ['review_new_leads' => true]]);
    $lead = intakeLead($source);

    app(LeadReviewer::class)->reject($lead, User::factory()->create(), RejectionReason::Test, 'Internal test entry');
    $source->update(['settings' => null]);
    intakeLead($source, ['externalId' => 'repeat-1']);

    expect($lead->refresh())
        ->review_status->toBe(ReviewStatus::Rejected)
        ->review_rejection_reason->toBe(RejectionReason::Test)
        ->distribution_status->toBe(DistributionStatus::NotDistributable)
        ->distribution_reason->toBe('rejected_in_review')
        ->submissions_count->toBe(2)
        ->and(lmsDeliveryOf($lead))->toBeFalse();
});

it('flags a lead without a valid mobile and refuses to approve it until it is corrected', function () {
    $lead = intakeLead(LeadSource::factory()->create(), ['mobile' => null, 'rawMobile' => '12345', 'email' => 'asha@example.com']);

    expect($lead)
        ->distribution_status->toBe(DistributionStatus::NotDistributable)
        ->distribution_reason->toBe('no_valid_mobile')
        ->review_reason->toBe(ReviewReason::DataProblem);

    expect(fn () => app(LeadReviewer::class)->approve($lead, User::factory()->create()))
        ->toThrow(ValidationException::class, 'No valid Indian mobile number. Correct the details before approving.');
});

it('leaves data problems out of the queue when the organization switches that off', function () {
    $this->organization->update(['settings' => ['review' => ['data_problems' => false]]]);

    $lead = intakeLead(LeadSource::factory()->create(), ['mobile' => null, 'email' => 'asha@example.com']);

    expect($lead->review_status)->toBeNull()
        ->and($lead->distribution_reason)->toBe('no_valid_mobile');
});

it('resolves a flagged lead when a repeat submission brings a valid mobile', function () {
    $source = LeadSource::factory()->create();
    $lead = intakeLead($source, ['mobile' => null, 'email' => 'asha@example.com']);

    intakeLead($source, ['email' => 'asha@example.com', 'mobile' => '9876543210']);

    expect($lead->refresh())
        ->review_status->toBe(ReviewStatus::Approved)
        ->reviewed_by_user_id->toBeNull()
        ->distribution_status->toBe(DistributionStatus::Pending)
        ->and(lmsDeliveryOf($lead))->toBeTrue();
});

it('sends a lead whose customer refused consent only when the reviewer says why', function () {
    $refused = new ConsentStatement(ConsentPurpose::LeadContact, ConsentStatus::Denied, ConsentSource::PartnerApi);
    $lead = intakeLead(LeadSource::factory()->create(), ['consents' => [$refused]]);
    $reviewer = User::factory()->create();

    expect($lead->review_reason)->toBe(ReviewReason::NoConsent)
        ->and(fn () => app(LeadReviewer::class)->approve($lead, $reviewer))->toThrow(ValidationException::class);

    app(LeadReviewer::class)->approve($lead, $reviewer, 'Customer called back on 14 Dec asking for the loan');

    expect(lmsDeliveryOf($lead->refresh()))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'lead.review_approved')->sole()->properties)->toMatchArray(['consent_overridden' => true]);
});

it('refuses to decide a lead that is not waiting for review', function () {
    $lead = intakeLead(LeadSource::factory()->create());

    expect(fn () => app(LeadReviewer::class)->reject($lead, User::factory()->create(), RejectionReason::Junk))
        ->toThrow(ValidationException::class, 'This lead is not waiting for review.');
});
