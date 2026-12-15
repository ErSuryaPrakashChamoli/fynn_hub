<?php

use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReviewStatus;
use App\Models\AudienceSegment;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\Workspace;
use App\Services\Marketing\AudienceResolver;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * @param  array<string, mixed>  $rules
 * @return list<int>
 */
function audienceContacts(array $rules): array
{
    $segment = AudienceSegment::factory()->create(['rules' => AudienceResolver::check($rules)]);

    return app(AudienceResolver::class)->recipients($segment)->pluck('contact_id')->sort()->values()->all();
}

it('includes each person once, with their latest matching enquiry', function () {
    $contact = Contact::factory()->create();
    Lead::factory()->create(['contact_id' => $contact->id]);
    $latest = Lead::factory()->create(['contact_id' => $contact->id]);
    $other = Lead::factory()->create();

    $segment = AudienceSegment::factory()->create();

    expect(app(AudienceResolver::class)->recipients($segment)->all())->toBe([
        ['contact_id' => $contact->id, 'lead_id' => $latest->id],
        ['contact_id' => $other->contact_id, 'lead_id' => $other->id],
    ])->and(app(AudienceResolver::class)->count($segment))->toBe(2);
});

it('never includes enquiries rejected as junk, or another client\'s leads', function () {
    $kept = Lead::factory()->create(['review_status' => ReviewStatus::Approved]);
    $pending = Lead::factory()->create(['review_status' => ReviewStatus::Pending]);
    Lead::factory()->create(['review_status' => ReviewStatus::Rejected]);
    Lead::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);

    expect(audienceContacts([]))->toBe(collect([$kept->contact_id, $pending->contact_id])->sort()->values()->all());
});

it('applies each rule', function (Closure $rules, Closure $matching, Closure $other) {
    $set = $rules();
    $match = Lead::factory()->create($matching());
    Lead::factory()->create($other());

    expect(audienceContacts($set))->toBe([$match->contact_id]);
})->with([
    'source' => [
        fn () => ['sources' => [LeadSource::factory()->create(['code' => 'aud-a'])->id]],
        fn () => ['lead_source_id' => LeadSource::query()->where('code', 'aud-a')->value('id')],
        fn () => [],
    ],
    'channel' => [fn () => ['channels' => [LeadChannel::Referral->value]], fn () => ['channel' => LeadChannel::Referral], fn () => ['channel' => LeadChannel::Website]],
    'product' => [
        fn () => ['products' => [LoanProduct::factory()->create(['code' => 'aud-p'])->id]],
        fn () => ['loan_product_id' => LoanProduct::query()->where('code', 'aud-p')->value('id')],
        fn () => [],
    ],
    'progress at least' => [fn () => ['min_milestone' => LmsMilestone::Application->value], fn () => ['lms_milestone' => LmsMilestone::Application], fn () => ['lms_milestone' => LmsMilestone::Qualified]],
    'still open' => [fn () => ['open_only' => true], fn () => ['lms_outcome' => null], fn () => ['lms_outcome' => LmsOutcome::NotInterested]],
    'outcome' => [fn () => ['outcomes' => [LmsOutcome::CarryForward->value]], fn () => ['lms_outcome' => LmsOutcome::CarryForward], fn () => ['lms_outcome' => LmsOutcome::Dropped]],
    'recent' => [fn () => ['received_within_days' => 30], fn () => ['received_at' => now()->subDays(29)], fn () => ['received_at' => now()->subDays(31)]],
    'quality' => [fn () => ['min_quality_score' => 60], fn () => ['quality_score' => 60], fn () => ['quality_score' => 59]],
    'city, any case' => [fn () => ['cities' => [' PUNE ']], fn () => ['city' => 'Pune'], fn () => ['city' => 'Mumbai']],
]);

it('refuses rules that cannot work', function (array $rules, string $field) {
    expect(fn () => AudienceResolver::check($rules))->toThrow(function (ValidationException $exception) use ($field) {
        expect($exception->errors())->toHaveKey($field);
    });
})->with([
    'open and with an outcome' => [['open_only' => true, 'outcomes' => ['dropped']], 'outcomes'],
    'unknown progress' => [['min_milestone' => 'won'], 'min_milestone'],
    'unknown channel' => [['channels' => ['fax']], 'channels.0'],
    'quality above 100' => [['min_quality_score' => 101], 'min_quality_score'],
    'no days' => [['received_within_days' => 0], 'received_within_days'],
]);

it('keeps only the rules that were set, tidied', function () {
    expect(AudienceResolver::check([
        'sources' => ['3', 3, '7'],
        'channels' => [],
        'open_only' => false,
        'min_quality_score' => '0',
        'cities' => [' Pune', 'pune', 'NASHIK'],
        'received_within_days' => null,
    ]))->toBe([
        'sources' => [3, 7],
        'min_quality_score' => 0,
        'cities' => ['pune', 'nashik'],
    ]);
});

it('describes the rules in words', function () {
    $source = LeadSource::factory()->create(['name' => 'Website']);

    expect(AudienceResolver::describe(['sources' => [$source->id], 'min_milestone' => 'qualified', 'open_only' => true, 'cities' => ['pune']]))
        ->toBe(['Source: Website', 'Reached at least: Qualified', 'Still open (no outcome yet)', 'City: Pune'])
        ->and(AudienceResolver::describe([]))->toBe(['Everyone with an enquiry']);
});
