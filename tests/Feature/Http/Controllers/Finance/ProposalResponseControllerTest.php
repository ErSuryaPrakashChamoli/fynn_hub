<?php

use App\Enums\ChargeFrequency;
use App\Enums\ProposalStatus;
use App\Enums\UserRole;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Models\User;
use App\Services\Clients\ProposalManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    Notification::fake();
    $this->organization->update(['name' => 'FynnEdge']);
    $prospect = Prospect::factory()->create(['company_name' => 'Acme Housing Finance']);
    $draft = Proposal::factory()->withLine(unitPrice: 40000)->withLine(ChargeFrequency::OneTime, 25000)->create(['prospect_id' => $prospect->id, 'title' => 'Growing Acme on social media']);
    $this->proposal = app(ProposalManager::class)->send(app(ProposalManager::class)->recalculate($draft), 'riya@acme.test', User::factory()->role(UserRole::AccountManager)->create());
    $this->link = app(ProposalManager::class)->link($this->proposal);
    TenantContext::forget();
});

it('shows the proposal and how to answer it on its private link', function () {
    $this->get($this->link)
        ->assertOk()
        ->assertSee('Growing Acme on social media')
        ->assertSee('For Acme Housing Finance')
        ->assertSee('₹40,000.00')
        ->assertSee('₹25,000.00')
        ->assertSee('I accept this proposal on behalf of Acme Housing Finance.')
        ->assertSee('action="'.e($this->link).'"', false);
});

it('opens only with an intact signature', function (Closure $url) {
    $this->get($url($this->link, $this->proposal))->assertForbidden();
})->with([
    'unsigned' => [fn (string $link, Proposal $proposal) => route('proposals.show', ['proposal' => $proposal->id])],
    'another proposal\'s number' => [fn (string $link, Proposal $proposal) => str_replace('/proposals/'.$proposal->id, '/proposals/'.($proposal->id + 1), $link)],
]);

it('takes an acceptance with the person\'s name, then shows it as accepted', function () {
    $this->post($this->link, ['answer' => 'accept', 'name' => 'Riya Sen', 'confirm' => '1'], ['REMOTE_ADDR' => '203.0.113.9'])
        ->assertRedirect($this->link);

    expect($this->proposal->fresh())->status->toBe(ProposalStatus::Accepted)->accepted_by_name->toBe('Riya Sen')->response_ip->toBe('203.0.113.9');

    $this->get($this->link)
        ->assertOk()
        ->assertSee('Accepted by Riya Sen on 15 Dec 2026')
        ->assertDontSee('Accept the proposal');
});

it('asks for a name and a confirmation before accepting', function (array $form, string $error) {
    $this->from($this->link)->post($this->link, ['answer' => 'accept', ...$form])->assertSessionHasErrors();

    expect($this->proposal->fresh()->status)->toBe(ProposalStatus::Sent);

    $this->followingRedirects()->from($this->link)->post($this->link, ['answer' => 'accept', ...$form])->assertSee($error);
})->with([
    'no name' => [['confirm' => '1'], 'Enter your name to accept.'],
    'not confirmed' => [['name' => 'Riya Sen'], 'Confirm that you accept the proposal.'],
]);

it('takes a decline with an optional reason', function () {
    $this->post($this->link, ['answer' => 'decline', 'reason' => 'Went with an in-house team'])->assertRedirect($this->link);

    expect($this->proposal->fresh())->status->toBe(ProposalStatus::Declined)->response_note->toBe('Went with an in-house team');

    $this->get($this->link)->assertSee('This proposal was declined on 15 Dec 2026.')->assertDontSee('Decline</button>', false);
});

it('takes no answer once the proposal has expired, and says so', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-15 09:00', 'Asia/Kolkata'));

    $this->get($this->link)->assertOk()->assertSee('This proposal expired on 14 Jan 2027.')->assertDontSee('Accept the proposal');

    $this->followingRedirects()->post($this->link, ['answer' => 'accept', 'name' => 'Riya Sen', 'confirm' => '1'])->assertSee('This proposal expired on 14 Jan 2027.');

    expect($this->proposal->fresh()->status)->toBe(ProposalStatus::Sent);
});

it('says a withdrawn proposal was withdrawn, without showing it', function () {
    $this->proposal->forceFill(['status' => ProposalStatus::Withdrawn])->save();

    $this->get($this->link)->assertOk()->assertSee('FynnEdge has withdrawn this proposal.')->assertDontSee('₹40,000.00');
});

it('never shows a draft, even with a valid signature', function () {
    $draft = Proposal::query()->withoutGlobalScopes()->create([
        'organization_id' => $this->organization->id, 'prospect_id' => $this->proposal->prospect_id, 'title' => 'Second thoughts',
        'status' => ProposalStatus::Draft, 'currency' => 'INR', 'valid_until' => '2027-01-31',
    ]);

    $this->get(URL::signedRoute('proposals.show', ['proposal' => $draft->id]))->assertNotFound();
});
