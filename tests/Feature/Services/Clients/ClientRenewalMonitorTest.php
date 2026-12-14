<?php

use App\Enums\AlertStatus;
use App\Enums\ClientDocumentStatus;
use App\Models\Alert;
use App\Models\ClientDocument;
use App\Services\Clients\ClientDocumentStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('alerts once per signed document entering its notice period and expires lapsed ones', function () {
    $soon = ClientDocument::factory()->create(['expires_on' => today()->addDays(20)]);
    $later = ClientDocument::factory()->create(['expires_on' => today()->addDays(60)]);
    $customNotice = ClientDocument::factory()->create(['expires_on' => today()->addDays(60), 'renewal_notice_days' => 90]);
    $lapsed = ClientDocument::factory()->create(['expires_on' => today()->subDay()]);
    $draft = ClientDocument::factory()->create(['expires_on' => today()->addDays(5), 'status' => ClientDocumentStatus::Draft]);

    $this->artisan('fynnhub:client-renewals')->assertSuccessful();
    $this->artisan('fynnhub:client-renewals')->assertSuccessful();

    expect(Alert::query()->pluck('key')->sort()->values()->all())->toBe(collect([$soon, $customNotice, $lapsed])
        ->map(fn (ClientDocument $document): string => ClientDocumentStore::renewalAlertKey($document))->sort()->values()->all())
        ->and(Alert::query()->where('occurrences', '>', 1)->exists())->toBeFalse()
        ->and($lapsed->fresh()->status)->toBe(ClientDocumentStatus::Expired)
        ->and($soon->fresh()->status)->toBe(ClientDocumentStatus::Signed)
        ->and($later->fresh()->renewal_alerted_at)->toBeNull()
        ->and($draft->fresh()->renewal_alerted_at)->toBeNull();
});

it('re-arms the reminder and clears the alert when a document is renewed', function () {
    $document = ClientDocument::factory()->create(['expires_on' => today()->addDays(10)]);
    $this->artisan('fynnhub:client-renewals');

    app(ClientDocumentStore::class)->update($document->fresh(), ['expires_on' => today()->addYear()->toDateString()]);

    expect($document->fresh()->renewal_alerted_at)->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});
