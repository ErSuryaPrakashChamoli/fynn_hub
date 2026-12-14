<?php

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\DistributionStatus;
use App\Enums\RejectionReason;
use App\Enums\ReviewReason;
use App\Enums\ReviewStatus;
use App\Enums\UserRole;
use App\Filament\Pages\ReviewQueue;
use App\Models\Lead;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function leadInReview(ReviewReason $reason, array $attributes = []): Lead
{
    return Lead::factory()->create([
        'distribution_status' => $reason->isHold() ? DistributionStatus::HeldForReview : DistributionStatus::NotDistributable,
        'distribution_reason' => $reason === ReviewReason::NoConsent ? 'no_consent' : null,
        'review_status' => ReviewStatus::Pending,
        'review_reason' => $reason,
        ...$attributes,
    ]);
}

it('lists only the leads waiting for review', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $waiting = leadInReview(ReviewReason::SourceRequiresReview);
    $decided = leadInReview(ReviewReason::SourceRequiresReview, ['review_status' => ReviewStatus::Approved]);
    $untouched = Lead::factory()->create();

    Livewire::test(ReviewQueue::class)
        ->assertCanSeeTableRecords([$waiting])
        ->assertCanNotSeeTableRecords([$decided, $untouched]);
});

it('approves a held lead from the queue and sends it to the LMS', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = leadInReview(ReviewReason::LowQuality);

    Livewire::test(ReviewQueue::class)
        ->callAction(TestAction::make('approveReview')->table($lead), ['note' => 'Checked by phone'])
        ->assertNotified('Lead approved')
        ->assertCanNotSeeTableRecords([$lead]);

    expect($lead->refresh())
        ->review_status->toBe(ReviewStatus::Approved)
        ->distribution_status->toBe(DistributionStatus::Pending);
});

it('rejects selected leads with one reason', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $leads = collect([leadInReview(ReviewReason::SourceRequiresReview), leadInReview(ReviewReason::LowQuality)]);

    Livewire::test(ReviewQueue::class)
        ->selectTableRecords($leads->pluck('id')->all())
        ->callAction(TestAction::make('rejectSelected')->table()->bulk(), ['reason' => RejectionReason::Junk->value])
        ->assertNotified('2 leads rejected');

    expect(Lead::query()->where('review_rejection_reason', RejectionReason::Junk)->count())->toBe(2);
});

it('skips leads with a refused consent when approving a selection', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $held = leadInReview(ReviewReason::SourceRequiresReview);
    $refused = leadInReview(ReviewReason::NoConsent);
    $refused->contact->consentRecords()->create(['purpose' => ConsentPurpose::LeadContact, 'channel' => 'any', 'status' => ConsentStatus::Denied, 'source' => ConsentSource::PartnerApi, 'captured_at' => now()]);

    Livewire::test(ReviewQueue::class)
        ->selectTableRecords([$held->id, $refused->id])
        ->callAction(TestAction::make('approveSelected')->table()->bulk())
        ->assertNotified('1 lead approved');

    expect($held->refresh()->review_status)->toBe(ReviewStatus::Approved)
        ->and($refused->refresh()->review_status)->toBe(ReviewStatus::Pending);
});

it('is closed to members who may not review leads', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    $this->get(ReviewQueue::getUrl())->assertForbidden();
});
