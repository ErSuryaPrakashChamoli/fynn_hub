<?php

use App\Enums\AgreementStatus;
use App\Enums\ChargeFrequency;
use App\Enums\InvoiceStatus;
use App\Enums\OperatingMode;
use App\Enums\ProposalStatus;
use App\Enums\ProspectStage;
use App\Enums\TaxMode;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Notifications\ProposalAnswered;
use App\Notifications\ProposalNotification;
use App\Services\Clients\ProposalDocument;
use App\Services\Clients\ProposalManager;
use App\Services\Clients\ProspectPipeline;
use App\Services\Finance\Invoicing;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * A prospect's proposal: social media management at 40,000 a month and a
 * one-time brand identity at 25,000 (two logo options at 12,500).
 */
function socialMediaProposal(ProspectStage $stage = ProspectStage::Qualified): Proposal
{
    $prospect = Prospect::factory()->stage($stage)->create(['company_name' => 'Acme Housing Finance', 'contact_name' => 'Riya Sen', 'contact_email' => 'riya@acme.test']);
    $service = Service::factory()->create(['name' => 'Social media management']);
    $proposal = Proposal::factory()->create(['prospect_id' => $prospect->id, 'title' => 'Growing Acme on social media', 'starts_on' => '2027-01-01']);
    $proposal->lines()->create(['position' => 1, 'service_id' => $service->id, 'description' => 'Social media management — 3 platforms', 'frequency' => ChargeFrequency::Monthly, 'quantity' => 1, 'unit_price' => 40000]);
    $proposal->lines()->create(['position' => 2, 'description' => 'Brand identity: logo options', 'frequency' => ChargeFrequency::OneTime, 'quantity' => 2, 'unit_price' => 12500]);

    return app(ProposalManager::class)->recalculate($proposal);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->organization->update(['operating_mode' => OperatingMode::Agency]);
    $this->seller = User::factory()->role(UserRole::AccountManager)->create(['email' => 'seller@fynnedge.test']);
    $this->proposals = app(ProposalManager::class);
    Notification::fake();
});

it('totals a draft\'s monthly and one-time lines separately, before tax', function () {
    $proposal = socialMediaProposal();

    expect($proposal)->monthly_total->toBe('40000.00')->one_time_total->toBe('25000.00')
        ->and($proposal->lines->pluck('amount')->all())->toBe(['40000.00', '25000.00']);
});

it('sends a proposal with its private link, fixes it, and moves the prospect to "Proposal sent"', function () {
    $proposal = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);

    expect($proposal)->status->toBe(ProposalStatus::Sent)->sent_to->toBe('riya@acme.test')->sent_by_user_id->toBe($this->seller->id)
        ->and($proposal->prospect->fresh()->stage)->toBe(ProspectStage::ProposalSent)
        ->and(AuditLog::query()->where('action', 'proposal.sent')->sole()->description)->toBe('Proposal "Growing Acme on social media" sent')
        ->and(fn () => $this->proposals->recalculate($proposal))->toThrow(ValidationException::class, 'Only a draft');

    Notification::assertSentOnDemand(ProposalNotification::class, function (ProposalNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($proposal): bool {
        $mail = $notification->toMail($notifiable)->render();

        return $notifiable->routes['mail'] === 'riya@acme.test'
            && $notification->url === $this->proposals->link($proposal)
            && str_contains($notification->url, 'signature=')
            && str_contains($mail, 'Growing Acme on social media')
            && str_contains($mail, '₹40,000.00')
            && str_contains($mail, '₹25,000.00');
    });
});

it('sends on the last day the proposal is valid', function () {
    $proposal = socialMediaProposal();
    $proposal->update(['valid_until' => '2026-12-15']);

    expect($this->proposals->send($proposal, 'riya@acme.test', $this->seller)->status)->toBe(ProposalStatus::Sent);
});

it('leaves a prospect already negotiating where it is, and sends again without changing anything', function () {
    $proposal = $this->proposals->send(socialMediaProposal(ProspectStage::Negotiation), 'riya@acme.test', $this->seller);
    $again = $this->proposals->send($proposal, 'cfo@acme.test', $this->seller);

    expect($again)->status->toBe(ProposalStatus::Sent)->sent_to->toBe('cfo@acme.test')
        ->and($proposal->prospect->fresh()->stage)->toBe(ProspectStage::Negotiation)
        ->and(AuditLog::query()->where('action', 'proposal.sent')->pluck('description')->all())->toBe([
            'Proposal "Growing Acme on social media" sent',
            'Proposal "Growing Acme on social media" sent again',
        ]);

    Notification::assertSentOnDemandTimes(ProposalNotification::class, 2);
});

it('refuses to send a proposal that is incomplete, expired or already answered', function (Closure $arrange, string $email, string $message) {
    $proposal = socialMediaProposal();
    $arrange($proposal, $this->proposals, $this->seller);
    Notification::fake();

    expect(fn () => $this->proposals->send($proposal, $email, $this->seller))->toThrow(ValidationException::class, $message);

    Notification::assertNothingSent();
})->with([
    'a monthly line without a service' => [fn (Proposal $proposal) => $proposal->lines()->where('frequency', ChargeFrequency::Monthly)->update(['service_id' => null]), 'riya@acme.test', 'needs a service from your catalogue'],
    'nothing priced' => [fn (Proposal $proposal) => $proposal->lines()->update(['unit_price' => 0]), 'riya@acme.test', 'at least one line with an amount'],
    'past its date' => [fn (Proposal $proposal) => $proposal->update(['valid_until' => '2026-12-14']), 'riya@acme.test', 'expired on 14 Dec 2026'],
    'not an address' => [fn () => null, 'riya at acme', 'valid email address'],
    'addressed to nobody' => [fn (Proposal $proposal) => $proposal->update(['prospect_id' => null]), 'riya@acme.test', 'Choose the prospect or client'],
    'already accepted' => [function (Proposal $proposal, ProposalManager $proposals, User $seller): void {
        $proposals->send($proposal, 'riya@acme.test', $seller);
        $proposals->accept($proposal, 'Riya Sen');
    }, 'riya@acme.test', 'This proposal is Accepted'],
]);

it('records an acceptance through the link once, and tells the member who sent it', function () {
    $proposal = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);

    $accepted = $this->proposals->accept($proposal, '  Riya Sen ', ip: '203.0.113.9');

    expect($accepted)->status->toBe(ProposalStatus::Accepted)->accepted_by_name->toBe('Riya Sen')->response_ip->toBe('203.0.113.9')
        ->recorded_by_user_id->toBeNull()->responded_at->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'proposal.accepted')->sole())
        ->description->toBe('Proposal "Growing Acme on social media" accepted by Acme Housing Finance')
        ->properties->toBe(['via' => 'link'])
        ->and(fn () => $this->proposals->decline($proposal, 'Changed our mind'))->toThrow(ValidationException::class, 'can no longer be answered')
        ->and(fn () => $this->proposals->accept($proposal, ''))->toThrow(ValidationException::class, 'name of the person accepting');

    Notification::assertSentTo($this->seller, ProposalAnswered::class, fn (ProposalAnswered $notification): bool => str_contains($notification->url, '/proposals/'.$proposal->id));
});

it('lets staff record an answer agreed another way, even after the link has expired', function () {
    $proposal = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);
    $this->travelTo(CarbonImmutable::parse('2027-01-15 00:30', 'Asia/Kolkata'));

    expect($proposal->fresh()->isExpired())->toBeTrue()
        ->and(fn () => $this->proposals->accept($proposal, 'Riya Sen', ip: '203.0.113.9'))->toThrow(ValidationException::class, 'expired on 14 Jan 2027');

    $declined = $this->proposals->decline($proposal, 'Went with an in-house team', $this->seller, '203.0.113.9');

    expect($declined)->status->toBe(ProposalStatus::Declined)->response_note->toBe('Went with an in-house team')
        ->recorded_by_user_id->toBe($this->seller->id)->response_ip->toBeNull()
        ->and(AuditLog::query()->where('action', 'proposal.declined')->sole()->properties)->toBe(['via' => 'staff']);

    Notification::assertNotSentTo($this->seller, ProposalAnswered::class);
});

it('counts a sent proposal as expired from the day after it is valid until, in the organization\'s calendar', function () {
    $proposal = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);
    $proposal->update(['valid_until' => '2026-12-15']);

    $this->travelTo(CarbonImmutable::parse('2026-12-15 23:59', 'Asia/Kolkata'));
    expect($proposal->fresh()->isExpired())->toBeFalse()
        ->and(Proposal::query()->expired()->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 00:01', 'Asia/Kolkata'));
    expect($proposal->fresh()->isExpired())->toBeTrue()
        ->and(Proposal::query()->expired()->count())->toBe(1);
});

it('withdraws only a sent, unanswered proposal', function () {
    $draft = socialMediaProposal();

    expect(fn () => $this->proposals->withdraw($draft, $this->seller))->toThrow(ValidationException::class, 'Only a sent proposal');

    $withdrawn = $this->proposals->withdraw($this->proposals->send($draft, 'riya@acme.test', $this->seller), $this->seller);

    expect($withdrawn->status)->toBe(ProposalStatus::Withdrawn)
        ->and(fn () => $this->proposals->accept($withdrawn, 'Riya Sen'))->toThrow(ValidationException::class, 'This proposal is Withdrawn');
});

it('copies a proposal into a new draft with the same lines, valid for 30 days from today', function () {
    $sent = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);
    $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00', 'Asia/Kolkata'));

    $copy = $this->proposals->copy($sent, $this->seller);

    expect($copy)->status->toBe(ProposalStatus::Draft)->prospect_id->toBe($sent->prospect_id)->created_by_user_id->toBe($this->seller->id)
        ->valid_until->toDateString()->toBe('2027-03-12')->starts_on->toBeNull()
        ->monthly_total->toBe('40000.00')->one_time_total->toBe('25000.00')
        ->and($copy->lines->map->only(['description', 'frequency', 'quantity', 'unit_price', 'service_agreement_id'])->all())
        ->toBe($sent->lines->map->only(['description', 'frequency', 'quantity', 'unit_price', 'service_agreement_id'])->all());
});

it('sets up an accepted proposal once the prospect is won: draft agreements and one draft invoice, each made once', function () {
    $this->organization->forceFill(['settings' => [...$this->organization->settings ?? [], 'billing' => [
        'legal_name' => 'FynnEdge Marketing LLP', 'address' => 'Pune', 'tax_mode' => TaxMode::Gst->value, 'tax_id' => '27AAPFU0939F1ZV',
        'state_code' => '27', 'default_tax_rate' => 18, 'default_sac_code' => '998361',
    ]]])->save();
    $proposal = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);
    $this->proposals->accept($proposal, 'Riya Sen');

    expect(fn () => $this->proposals->setUp($proposal, $this->seller))->toThrow(ValidationException::class, 'Win the prospect first');

    $workspace = app(ProspectPipeline::class)->win($proposal->prospect, $this->seller);
    $result = $this->proposals->setUp($proposal->fresh(), $this->seller);

    $agreement = ServiceAgreement::query()->sole();
    expect($proposal->fresh()->workspace_id)->toBe($workspace->id)
        ->and($result['agreements'])->toBe(1)
        ->and($agreement)->workspace_id->toBe($workspace->id)->status->toBe(AgreementStatus::Draft)
        ->monthly_fee->toBe('40000.00')->package_name->toBe('Social media management — 3 platforms')
        ->starts_on->toDateString()->toBe('2027-01-01')
        ->commitments->toBe($agreement->service->default_commitments)
        ->and($result['invoice'])->workspace_id->toBe($workspace->id)->status->toBe(InvoiceStatus::Draft)
        ->subtotal->toBe('25000.00')->tax_total->toBe('4500.00')->place_of_supply->toBe('27')
        ->and($result['invoice']->lines()->sole())->quantity->toBe('2.00')->unit_price->toBe('12500.00')->sac_code->toBe('998361');

    expect($this->proposals->setUp($proposal->fresh(), $this->seller))->toBe(['agreements' => 0, 'invoice' => null])
        ->and($this->proposals->hasSomethingToSetUp($proposal->fresh()))->toBeFalse();
});

it('frees one-time lines to be invoiced again when their invoice is voided or its draft deleted', function () {
    $this->organization->forceFill(['settings' => [...$this->organization->settings ?? [], 'billing' => ['legal_name' => 'FynnEdge Marketing LLP', 'address' => 'Pune']]])->save();
    $proposal = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);
    $this->proposals->accept($proposal, 'Riya Sen');
    app(ProspectPipeline::class)->win($proposal->prospect, $this->seller);

    $first = $this->proposals->setUp($proposal->fresh(), $this->seller)['invoice'];
    expect($this->proposals->hasSomethingToSetUp($proposal->fresh()))->toBeFalse();
    $first->delete();
    expect($this->proposals->hasSomethingToSetUp($proposal->fresh()))->toBeTrue();

    $second = $this->proposals->setUp($proposal->fresh(), $this->seller, agreements: false)['invoice'];
    app(Invoicing::class)->void(app(Invoicing::class)->issue($second, 15), 'Wrong amount');
    $third = $this->proposals->setUp($proposal->fresh(), $this->seller, agreements: false)['invoice'];

    expect($third)->not->toBeNull()->id->not->toBe($second->id)
        ->and(Invoice::query()->where('status', InvoiceStatus::Draft)->pluck('id')->all())->toBe([$third->id])
        ->and(ServiceAgreement::query()->count())->toBe(1);
});

it('sets up only what is asked for, and only an accepted proposal', function () {
    $proposal = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);
    app(ProspectPipeline::class)->win($proposal->prospect, $this->seller);

    expect(fn () => $this->proposals->setUp($proposal->fresh(), $this->seller))->toThrow(ValidationException::class, 'Only an accepted proposal')
        ->and($this->proposals->hasSomethingToSetUp($proposal->fresh()))->toBeFalse();

    $this->proposals->accept($proposal, 'Riya Sen');

    expect($this->proposals->setUp($proposal->fresh(), $this->seller, agreements: false)['agreements'])->toBe(0)
        ->and(ServiceAgreement::query()->count())->toBe(0)
        ->and(Invoice::query()->count())->toBe(1)
        ->and($this->proposals->setUp($proposal->fresh(), $this->seller, invoice: false))->toBe(['agreements' => 1, 'invoice' => null])
        ->and(Invoice::query()->count())->toBe(1);
});

it('refuses to turn a monthly line into an agreement once its service has left the catalogue', function () {
    $proposal = $this->proposals->send(socialMediaProposal(), 'riya@acme.test', $this->seller);
    $this->proposals->accept($proposal, 'Riya Sen');
    app(ProspectPipeline::class)->win($proposal->prospect, $this->seller);
    $proposal->lines()->where('frequency', ChargeFrequency::Monthly)->update(['service_id' => null]);

    expect(fn () => $this->proposals->setUp($proposal->fresh(), $this->seller))->toThrow(ValidationException::class, 'no longer names a service in your catalogue')
        ->and(ServiceAgreement::query()->count())->toBe(0)
        ->and(Invoice::query()->count())->toBe(0);
});

it('says amounts exclude tax only when the organization charges it', function (array $billing, ?string $note) {
    $this->organization->forceFill(['settings' => ['billing' => $billing]])->save();

    expect(app(ProposalDocument::class)->data(socialMediaProposal())['tax_note'])->toBe($note);
})->with([
    'GST' => [['tax_mode' => 'gst'], 'Amounts exclude GST, charged at the rate that applies when invoiced.'],
    'a named tax' => [['tax_mode' => 'simple', 'tax_label' => 'VAT'], 'Amounts exclude VAT, charged at the rate that applies when invoiced.'],
    'no tax' => [['tax_mode' => 'none'], null],
]);
