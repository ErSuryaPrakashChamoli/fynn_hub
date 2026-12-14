<?php

use App\Enums\DeliveryTarget;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
use App\Services\Distribution\LeadDistributor;
use App\Services\Leads\LeadCorrector;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

it('gives a contact without a valid mobile the corrected one and rescores the lead', function () {
    $contact = Contact::factory()->withoutMobile()->create();
    $lead = Lead::factory()->for($contact)->create(['quality_score' => 10]);

    app(LeadCorrector::class)->correct($lead, ['mobile' => '+91 98765 43210', 'customer_name' => 'Asha Verma'], User::factory()->create());

    expect($lead->refresh())
        ->contact_id->toBe($contact->id)
        ->customer_name->toBe('Asha Verma')
        ->quality_score->toBeGreaterThan(10)
        ->and($contact->refresh()->mobile)->toBe('9876543210')
        ->and(AuditLog::query()->where('action', 'lead.corrected')->sole()->properties)->toBe(['fields' => ['customer_name', 'mobile']]);
});

it('links the lead to the person who already has the corrected mobile', function () {
    $owner = Contact::factory()->withMobile('9876543210')->create();
    $lead = Lead::factory()->for(Contact::factory()->withMobile('9123456789'))->create();

    app(LeadCorrector::class)->correct($lead, ['mobile' => '9876543210'], User::factory()->create());

    expect($lead->refresh()->contact_id)->toBe($owner->id);
});

it('gives a new person the corrected mobile when the old contact has a different valid one', function () {
    $old = Contact::factory()->withMobile('9123456789')->create();
    $lead = Lead::factory()->for($old)->create();

    app(LeadCorrector::class)->correct($lead, ['mobile' => '9876543210'], User::factory()->create());

    expect($lead->refresh()->contact_id)->not->toBe($old->id)
        ->and($lead->contact->mobile)->toBe('9876543210')
        ->and($old->refresh()->mobile)->toBe('9123456789');
});

it('refuses an invalid mobile and leads already sent to the LMS', function () {
    $lead = Lead::factory()->create();
    $user = User::factory()->create();

    expect(fn () => app(LeadCorrector::class)->correct($lead, ['mobile' => '12345'], $user))
        ->toThrow(ValidationException::class, 'Enter a valid 10-digit Indian mobile number.');

    app(LeadDistributor::class)->queue($lead);

    expect($lead->deliveries()->where('target', DeliveryTarget::Lms)->exists())->toBeTrue()
        ->and(fn () => app(LeadCorrector::class)->correct($lead, ['customer_name' => 'Asha'], $user))
        ->toThrow(ValidationException::class, 'This lead is already in the LMS. Correct it there.');
});
