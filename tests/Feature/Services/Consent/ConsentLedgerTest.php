<?php

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
use App\Models\AuditLog;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('takes the latest answer for the channel asked about or for all channels', function () {
    $contact = Contact::factory()->create();
    ConsentRecord::factory()->for($contact)->create(['captured_at' => now()->subDays(3)]);
    ConsentRecord::factory()->for($contact)->withdrawn()->create(['channel' => ConsentChannel::Call, 'captured_at' => now()->subDay()]);
    ConsentRecord::factory()->for($contact)->create(['channel' => ConsentChannel::WhatsApp, 'captured_at' => now()]);

    $ledger = app(ConsentLedger::class);

    expect($ledger->refuses($contact, ConsentPurpose::LeadContact, ConsentChannel::Call))->toBeTrue()
        ->and($ledger->refuses($contact, ConsentPurpose::LeadContact, ConsentChannel::WhatsApp))->toBeFalse()
        ->and($ledger->refuses($contact, ConsentPurpose::LeadContact, ConsentChannel::Email))->toBeFalse()
        ->and($ledger->current($contact, ConsentPurpose::Marketing))->toBeNull()
        ->and($ledger->refuses($contact, ConsentPurpose::Marketing))->toBeFalse();
});

it('records what the customer told a team member as a new, audited entry', function () {
    $lead = Lead::factory()->create();
    $user = User::factory()->create();
    ConsentRecord::factory()->for($lead->contact)->create(['captured_at' => now()->subMinute()]);

    app(ConsentLedger::class)->recordByOperator($lead, ConsentPurpose::LeadContact, ConsentChannel::Any, ConsentStatus::Withdrawn, 'Asked us to stop calling', $user);

    expect(ConsentRecord::query()->count())->toBe(2)
        ->and(app(ConsentLedger::class)->current($lead->contact, ConsentPurpose::LeadContact)->status)->toBe(ConsentStatus::Withdrawn)
        ->and(app(ConsentLedger::class)->current($lead->contact, ConsentPurpose::LeadContact)->recorded_by_user_id)->toBe($user->id)
        ->and(AuditLog::query()->where('action', 'consent.recorded')->sole()->properties)->toBe(['purpose' => 'lead_contact', 'channel' => 'any', 'status' => 'withdrawn']);
});
