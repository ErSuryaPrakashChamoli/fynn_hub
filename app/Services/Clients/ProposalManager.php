<?php

namespace App\Services\Clients;

use App\Enums\AgreementStatus;
use App\Enums\ChargeFrequency;
use App\Enums\InvoiceStatus;
use App\Enums\ProposalStatus;
use App\Enums\ProspectStage;
use App\Enums\ReportingFrequency;
use App\Enums\TaxMode;
use App\Models\Invoice;
use App\Models\Proposal;
use App\Models\ProposalLine;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Notifications\ProposalAnswered;
use App\Notifications\ProposalNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\InvoiceCalculator;
use App\Services\Finance\Invoicing;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * A proposal's life: priced while a draft, sent to the client with a
 * private link to read and answer it, answered (through the link or
 * recorded by staff), withdrawn or copied into a new draft, and, once
 * accepted, set up: draft service agreements for its monthly lines and a
 * draft invoice for its one-time lines.
 */
class ProposalManager
{
    /**
     * Prospects still at these stages move to "Proposal sent" when one is
     * sent to them.
     */
    private const StagesBeforeProposal = [ProspectStage::New, ProspectStage::Contacted, ProspectStage::Qualified];

    public function __construct(
        private InvoiceCalculator $calculator,
        private Invoicing $invoicing,
        private ProspectPipeline $pipeline,
        private AuditLogger $audit,
    ) {}

    /**
     * Works out a draft's line amounts and its monthly and one-time totals.
     */
    public function recalculate(Proposal $proposal): Proposal
    {
        if (! $proposal->isEditable()) {
            throw ValidationException::withMessages(['proposal' => 'Only a draft proposal can change.']);
        }

        $lines = $proposal->lines()->get();

        try {
            $result = $this->calculator->calculate(TaxMode::None, null, null, '', $lines
                ->map(fn (ProposalLine $line): array => ['quantity' => $line->quantity, 'unit_price' => $line->unit_price, 'tax_rate' => 0])
                ->all());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
        }

        $totals = [ChargeFrequency::Monthly->value => 0, ChargeFrequency::OneTime->value => 0];

        foreach ($lines->values() as $index => $line) {
            $amount = $result['lines'][$index]['amount'];
            $line->forceFill(['amount' => Invoicing::decimal($amount)])->save();
            $totals[$line->frequency->value] += $amount;
        }

        $proposal->forceFill([
            'monthly_total' => Invoicing::decimal($totals[ChargeFrequency::Monthly->value]),
            'one_time_total' => Invoicing::decimal($totals[ChargeFrequency::OneTime->value]),
        ])->save();

        return $proposal;
    }

    /**
     * Sends the proposal (or sends it again) to an email address, fixing a
     * draft. A prospect not yet past qualification moves to "Proposal
     * sent".
     */
    public function send(Proposal $proposal, string $email, User $actor): Proposal
    {
        $email = trim($email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['email' => 'Enter a valid email address.']);
        }

        $sent = DB::transaction(function () use ($proposal, $email, $actor): Proposal {
            $locked = Proposal::query()->lockForUpdate()->findOrFail($proposal->getKey());

            if (! in_array($locked->status, [ProposalStatus::Draft, ProposalStatus::Sent], true)) {
                throw ValidationException::withMessages(['proposal' => "This proposal is {$locked->status->getLabel()}: copy it into a new draft to propose again."]);
            }

            if ($locked->isEditable()) {
                $this->recalculate($locked);
                $this->checkComplete($locked);
            }

            if ($locked->valid_until->toDateString() < CarbonImmutable::today(TenantContext::timezone())->toDateString()) {
                throw ValidationException::withMessages(['valid_until' => 'This proposal expired on '.$locked->valid_until->format('d M Y').'. Copy it into a new draft with a later date.']);
            }

            $wasDraft = $locked->isEditable();
            $locked->forceFill([
                'status' => ProposalStatus::Sent,
                'sent_at' => now(),
                'sent_to' => $email,
                'sent_by_user_id' => $actor->getKey(),
            ])->save();

            $prospect = $locked->prospect;

            if ($prospect !== null && in_array($prospect->stage, self::StagesBeforeProposal, true)) {
                $this->pipeline->moveTo($prospect, ProspectStage::ProposalSent, $actor);
            }

            $this->audit->log('proposal.sent', 'Proposal "'.$locked->title.'" '.($wasDraft ? 'sent' : 'sent again'), $locked, user: $actor);

            return $locked;
        });

        Notification::route('mail', $email)->notify(new ProposalNotification($sent, $this->link($sent)));

        return $sent;
    }

    /**
     * The private link the client reads and answers the proposal through.
     * It is signed, so it cannot be guessed or altered, and does not
     * expire: the page itself says when the proposal has.
     */
    public function link(Proposal $proposal): string
    {
        return URL::signedRoute('proposals.show', ['proposal' => $proposal->getKey()]);
    }

    /**
     * Records the client's acceptance. Through the link, an expired
     * proposal can no longer be accepted; staff recording an acceptance
     * agreed another way may still do so.
     */
    public function accept(Proposal $proposal, string $acceptedBy, ?User $recordedBy = null, ?string $ip = null): Proposal
    {
        $acceptedBy = trim($acceptedBy);

        if ($acceptedBy === '' || mb_strlen($acceptedBy) > 200) {
            throw ValidationException::withMessages(['name' => 'Enter the name of the person accepting.']);
        }

        return $this->answer($proposal, ProposalStatus::Accepted, ['accepted_by_name' => $acceptedBy], $recordedBy, $ip);
    }

    public function decline(Proposal $proposal, ?string $reason = null, ?User $recordedBy = null, ?string $ip = null): Proposal
    {
        $reason = filled($reason) ? mb_substr(trim((string) $reason), 0, 500) : null;

        return $this->answer($proposal, ProposalStatus::Declined, ['response_note' => $reason], $recordedBy, $ip);
    }

    /**
     * Takes back a sent proposal the client has not answered: its link
     * stops accepting answers.
     */
    public function withdraw(Proposal $proposal, User $actor): Proposal
    {
        return DB::transaction(function () use ($proposal, $actor): Proposal {
            $locked = Proposal::query()->lockForUpdate()->findOrFail($proposal->getKey());

            if ($locked->status !== ProposalStatus::Sent) {
                throw ValidationException::withMessages(['proposal' => 'Only a sent proposal that has not been answered can be withdrawn.']);
            }

            $locked->forceFill(['status' => ProposalStatus::Withdrawn])->save();
            $this->audit->log('proposal.withdrawn', 'Proposal "'.$locked->title.'" withdrawn', $locked, user: $actor);

            return $locked;
        });
    }

    /**
     * A new draft with the same client, wording and lines, valid for the
     * organization's usual 30 days from today.
     */
    public function copy(Proposal $proposal, User $actor): Proposal
    {
        return DB::transaction(function () use ($proposal, $actor): Proposal {
            $today = CarbonImmutable::today(TenantContext::timezone());
            $copy = Proposal::query()->create([
                'workspace_id' => $proposal->workspace_id,
                'prospect_id' => $proposal->prospect_id,
                'title' => $proposal->title,
                'status' => ProposalStatus::Draft,
                'currency' => $proposal->currency,
                'valid_until' => $today->addDays(30)->toDateString(),
                'starts_on' => $proposal->starts_on !== null && $proposal->starts_on->toDateString() >= $today->toDateString() ? $proposal->starts_on->toDateString() : null,
                'introduction' => $proposal->introduction,
                'terms' => $proposal->terms,
                'created_by_user_id' => $actor->getKey(),
            ]);

            foreach ($proposal->lines()->get() as $line) {
                $copy->lines()->create($line->only(['position', 'service_id', 'description', 'frequency', 'quantity', 'unit_price']));
            }

            return $this->recalculate($copy);
        });
    }

    /**
     * Turns an accepted proposal into the client's work and billing: a
     * draft service agreement for each monthly line and one draft invoice
     * for the one-time lines, each made once (lines already set up are
     * skipped). The client must exist: a prospect is won first.
     *
     * @return array{agreements: int, invoice: ?Invoice}
     */
    public function setUp(Proposal $proposal, User $actor, bool $agreements = true, bool $invoice = true): array
    {
        return DB::transaction(function () use ($proposal, $actor, $agreements, $invoice): array {
            $locked = Proposal::query()->lockForUpdate()->findOrFail($proposal->getKey());

            if ($locked->status !== ProposalStatus::Accepted) {
                throw ValidationException::withMessages(['proposal' => 'Only an accepted proposal can be set up.']);
            }

            $workspace = $locked->clientWorkspace();

            if ($workspace === null) {
                throw ValidationException::withMessages(['proposal' => 'Win the prospect first: agreements and invoices belong to the client.']);
            }

            $lines = $locked->lines()->with('service')->lockForUpdate()->get();
            $created = 0;
            $draft = null;

            if ($agreements) {
                foreach ($lines->where('frequency', ChargeFrequency::Monthly)->whereNull('service_agreement_id') as $line) {
                    if ($line->service === null) {
                        throw ValidationException::withMessages(['proposal' => "\"{$line->description}\" no longer names a service in your catalogue. Add the agreement by hand."]);
                    }

                    $agreement = ServiceAgreement::query()->create([
                        'workspace_id' => $workspace->getKey(),
                        'service_id' => $line->service_id,
                        'package_name' => mb_substr($line->description, 0, 150),
                        'status' => AgreementStatus::Draft,
                        'starts_on' => ($locked->starts_on ?? CarbonImmutable::today(TenantContext::timezone()))->toDateString(),
                        'monthly_fee' => $line->amount,
                        'currency' => $locked->currency,
                        'commitments' => $line->service->default_commitments ?? [],
                        'reporting_frequency' => ReportingFrequency::Monthly,
                        'notes' => 'From the accepted proposal "'.$locked->title.'".',
                        'created_by_user_id' => $actor->getKey(),
                    ]);
                    $line->forceFill(['service_agreement_id' => $agreement->getKey()])->save();
                    $created++;
                }
            }

            $oneTime = $lines->where('frequency', ChargeFrequency::OneTime)->whereNull('invoice_line_id');

            if ($invoice && $oneTime->isNotEmpty()) {
                $profile = BillingProfile::for(TenantContext::organization());
                $draft = Invoice::query()->create([
                    'workspace_id' => $workspace->getKey(),
                    'status' => InvoiceStatus::Draft,
                    'currency' => $locked->currency,
                    'tax_mode' => $profile->taxMode,
                    'place_of_supply' => $this->invoicing->defaultPlaceOfSupply($workspace, $profile),
                    'notes' => 'As agreed in the proposal "'.$locked->title.'".',
                    'created_by_user_id' => $actor->getKey(),
                ]);

                foreach ($oneTime->values() as $index => $line) {
                    $invoiceLine = $draft->lines()->create([
                        'position' => $index + 1,
                        'description' => $line->description,
                        'sac_code' => $profile->defaultSacCode,
                        'quantity' => $line->quantity,
                        'unit_price' => $line->unit_price,
                        'tax_rate' => $profile->defaultTaxRate,
                    ]);
                    $line->forceFill(['invoice_line_id' => $invoiceLine->getKey()])->save();
                }

                $this->invoicing->recalculate($draft);
            }

            $this->audit->log('proposal.set_up', 'Proposal "'.$locked->title.'" set up for '.$workspace->name, $locked, array_filter([
                'agreements' => $created,
                'invoice_id' => $draft?->getKey(),
            ]), $actor);

            return ['agreements' => $created, 'invoice' => $draft];
        });
    }

    /**
     * Whether setting up the accepted proposal would still make anything.
     */
    public function hasSomethingToSetUp(Proposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::Accepted
            && $proposal->lines()
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('frequency', ChargeFrequency::Monthly)->whereNull('service_agreement_id'))
                    ->orWhere(fn ($query) => $query->where('frequency', ChargeFrequency::OneTime)->whereNull('invoice_line_id')))
                ->exists();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function answer(Proposal $proposal, ProposalStatus $answer, array $details, ?User $recordedBy, ?string $ip): Proposal
    {
        $answered = DB::transaction(function () use ($proposal, $answer, $details, $recordedBy, $ip): Proposal {
            $locked = Proposal::query()->lockForUpdate()->findOrFail($proposal->getKey());

            if ($locked->status !== ProposalStatus::Sent) {
                throw ValidationException::withMessages(['proposal' => "This proposal is {$locked->status->getLabel()} and can no longer be answered."]);
            }

            if ($recordedBy === null && $locked->isExpired()) {
                throw ValidationException::withMessages(['proposal' => 'This proposal expired on '.$locked->valid_until->format('d M Y').'.']);
            }

            $locked->forceFill([
                ...$details,
                'status' => $answer,
                'responded_at' => now(),
                'response_ip' => $recordedBy === null ? $ip : null,
                'recorded_by_user_id' => $recordedBy?->getKey(),
            ])->save();

            $verb = $answer === ProposalStatus::Accepted ? 'accepted' : 'declined';
            $this->audit->log("proposal.{$verb}", 'Proposal "'.$locked->title.'" '.$verb.' by '.$locked->clientName(), $locked, [
                'via' => $recordedBy === null ? 'link' : 'staff',
            ], $recordedBy);

            return $locked;
        });

        if ($recordedBy === null && $answered->sentBy !== null) {
            $answered->sentBy->notify(new ProposalAnswered($answered, route('filament.admin.resources.proposals.view', [
                'tenant' => $answered->organization?->slug,
                'record' => $answered->getKey(),
            ])));
        }

        return $answered;
    }

    /**
     * A draft is ready to send when it is addressed, prices something, and
     * each monthly line names a catalogue service.
     */
    private function checkComplete(Proposal $proposal): void
    {
        if ($proposal->workspace_id === null && $proposal->prospect_id === null) {
            throw ValidationException::withMessages(['proposal' => 'Choose the prospect or client the proposal is for.']);
        }

        $lines = $proposal->lines()->get();

        if ($lines->sum(fn (ProposalLine $line): int => Invoice::toMinor($line->amount)) <= 0) {
            throw ValidationException::withMessages(['proposal' => 'Add at least one line with an amount before sending.']);
        }

        if ($lines->contains(fn (ProposalLine $line): bool => $line->frequency === ChargeFrequency::Monthly && $line->service_id === null)) {
            throw ValidationException::withMessages(['proposal' => 'Each monthly line needs a service from your catalogue, so it can become a service agreement.']);
        }
    }
}
