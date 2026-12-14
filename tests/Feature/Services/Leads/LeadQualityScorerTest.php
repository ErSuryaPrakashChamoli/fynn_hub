<?php

use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LoanProduct;
use App\Services\Leads\LeadQualityScorer;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('scores a complete, verified, consented repeat enquiry 100 and lists every factor', function () {
    $contact = Contact::factory()->create();
    ConsentRecord::factory()->for($contact)->create();
    $lead = Lead::factory()->for($contact)->for(LoanProduct::factory(), 'product')->create([
        'customer_name' => 'Asha Verma',
        'requested_amount' => 500000,
        'monthly_income' => 60000,
        'city' => 'Pune',
        'submissions_count' => 2,
        'extra' => ['mobile_verified' => true],
    ]);

    $result = app(LeadQualityScorer::class)->score($lead);

    expect($result['score'])->toBe(100)
        ->and(array_column($result['factors'], 'key'))->toBe(['mobile', 'mobile_verified', 'email', 'name', 'product', 'amount', 'income', 'location', 'repeat_interest', 'consent']);
});

it('scores only what is known about a sparse lead', function () {
    $lead = Lead::factory()->for(Contact::factory()->withoutMobile())->create([
        'customer_name' => 'Asha Verma',
        'requested_amount' => null,
        'city' => null,
    ]);

    expect(app(LeadQualityScorer::class)->score($lead)['score'])->toBe(15);
});

it('penalises names that look like test entries', function (string $name) {
    $lead = Lead::factory()->create(['customer_name' => $name, 'city' => 'Pune', 'requested_amount' => 100000]);

    $result = app(LeadQualityScorer::class)->score($lead);

    expect(array_column($result['factors'], 'key'))->toContain('test_entry')->not->toContain('name')
        ->and($result['score'])->toBe(10);
})->with(['test', 'Test Test', 'asdf', 'aaaa', '1234']);

it('places scores in bands', function (?int $score, string $band) {
    expect(LeadQualityScorer::band($score))->toBe($band);
})->with([
    [null, 'Not scored'],
    [70, 'High (70–100)'],
    [69, 'Medium (40–69)'],
    [40, 'Medium (40–69)'],
    [39, 'Low (0–39)'],
]);
