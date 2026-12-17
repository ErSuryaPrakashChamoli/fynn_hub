<?php

namespace App\Services\Intake;

use App\Enums\AlertSeverity;
use App\Enums\DistributionStatus;
use App\Enums\ReviewStatus;
use App\Enums\StatusHistoryKind;
use App\Models\Contact;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadSubmission;
use App\Models\LoanProduct;
use App\Models\OutboundDelivery;
use App\Services\Consent\ConsentLedger;
use App\Services\Distribution\EligibilityPolicy;
use App\Services\Distribution\LeadDistributor;
use App\Services\Leads\LeadQualityScorer;
use App\Services\Leads\LeadReviewer;
use App\Services\Leads\LeadTimeline;
use App\Services\Leads\ProductResolver;
use App\Services\Leads\ReferenceGenerator;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\OutboundDispatcher;
use App\Services\Platform\Entitlements;
use App\Services\Platform\UsageMeter;
use App\Services\Platform\WorkspaceManager;
use App\Support\ClickIdentifiers;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantOwnershipException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The central intake pipeline every source goes through:
 *
 * 1. A source record + event already received is answered with its lead.
 * 2. The person is found or created (by mobile, then email).
 * 3. A repeat of an open lead (same person and product inside the duplicate
 *    window, or a website "reopened" event) becomes a submission on it.
 * 4. Otherwise a new lead is created with its Central Lead ID and reference,
 *    consent given with it is recorded, it is scored, and the eligibility
 *    policy and review rules decide whether it goes to the LMS, waits for
 *    a reviewer, or stays in FynnHub.
 *
 * Everything happens in one transaction; deliveries start after commit.
 */
class LeadIntake
{
    use DetectsConcurrencyErrors;

    private const Attempts = 3;

    public function __construct(
        private ContactResolver $contacts,
        private ProductResolver $products,
        private ReferenceGenerator $references,
        private EligibilityPolicy $policy,
        private LeadDistributor $distributor,
        private LeadTimeline $timeline,
        private OutboundDispatcher $dispatcher,
        private WorkspaceManager $workspaces,
        private UsageMeter $usage,
        private Entitlements $entitlements,
        private AlertManager $alerts,
        private ConsentLedger $consents,
        private LeadQualityScorer $quality,
        private LeadReviewer $reviewer,
    ) {}

    /**
     * Must run inside the organization that owns the source (the API, the
     * Meta fetcher and the importers all switch into it first).
     */
    public function ingest(IncomingLead $incoming, ?InboundMessage $message = null): IntakeResult
    {
        if (TenantContext::id() === null || TenantContext::id() !== $incoming->source->organization_id) {
            throw new TenantOwnershipException('Lead intake must run inside the organization that owns the lead source.');
        }

        $result = $this->transaction(fn (): IntakeResult => $this->process($incoming, $message));

        foreach ($result->deliveries as $delivery) {
            $this->dispatcher->dispatch($delivery);
        }

        if ($result->created) {
            $this->checkLeadAllowance();
        }

        return $result;
    }

    /**
     * Over the plan's monthly allowance, leads keep flowing (never lose a
     * customer's lead); the organization is alerted instead.
     */
    /**
     * Runs intake in one transaction, retried after a deadlock. On MySQL it
     * reads committed data: once the person's contact row is locked, the
     * check for their open lead must see a lead that a concurrent intake has
     * just committed, not the snapshot taken when this transaction first
     * read, or the same person gets two leads (DEF-20).
     *
     * @param  Closure(): IntakeResult  $process
     */
    private function transaction(Closure $process): IntakeResult
    {
        for ($attempt = 1; ; $attempt++) {
            if (DB::transactionLevel() === 0 && in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            try {
                return DB::transaction($process);
            } catch (Throwable $exception) {
                if ($attempt >= self::Attempts || DB::transactionLevel() > 0 || ! $this->causedByConcurrencyError($exception)) {
                    throw $exception;
                }
            }
        }
    }

    private function checkLeadAllowance(): void
    {
        $organization = TenantContext::organization();

        if ($organization !== null && $this->entitlements->isOverLeadAllowance($organization)) {
            $this->alerts->raise(
                'plan.lead_allowance_exceeded:'.now()->format('Y-m'),
                AlertSeverity::Warning,
                'Monthly lead allowance exceeded',
                'This organization has received '.$this->entitlements->leadsThisMonth($organization).' leads this month; the '.$organization->plan->getLabel().' plan includes '.$organization->plan->limit('leads_per_month').'. Leads are still being accepted.',
            );
        }
    }

    /**
     * The workspace a new lead belongs to: the Meta Page's, else the API
     * client's, else the source's, else the organization's default.
     */
    private function workspaceFor(IncomingLead $incoming, ?InboundMessage $message): int
    {
        return $incoming->workspaceId
            ?? $message?->apiClient?->workspace_id
            ?? $incoming->source->workspace_id
            ?? $this->workspaces->defaultFor((int) TenantContext::id())->getKey();
    }

    private function process(IncomingLead $incoming, ?InboundMessage $message): IntakeResult
    {
        if ($incoming->externalId !== null) {
            $previous = LeadSubmission::query()
                ->where('lead_source_id', $incoming->source->getKey())
                ->where('external_id', $incoming->externalId)
                ->where('event', $incoming->event)
                ->with('lead')
                ->first();

            if ($previous !== null) {
                $message?->forceFill(['lead_id' => $previous->lead_id])->save();

                return new IntakeResult($previous->lead, $previous, created: false, alreadyReceived: true);
            }
        }

        $contact = $this->contacts->resolve($incoming);
        $product = $this->products->resolve($incoming->product) ?? $this->products->resolve($incoming->productName) ?? $this->products->resolve('unspecified');

        $existing = $this->findOpenLead($incoming, $contact, $product);

        $result = $existing !== null
            ? $this->attachRepeat($existing, $incoming, $message, $product)
            : $this->createLead($incoming, $message, $contact, $product);

        $message?->forceFill(['lead_id' => $result->lead->getKey()])->save();
        $incoming->source->forceFill(['last_lead_at' => now()])->saveQuietly();

        return $result;
    }

    private function findOpenLead(IncomingLead $incoming, Contact $contact, ?LoanProduct $product): ?Lead
    {
        if ($incoming->isRepeatEvent() && $incoming->externalId !== null) {
            $lead = Lead::query()
                ->where('lead_source_id', $incoming->source->getKey())
                ->where('external_source_id', $incoming->externalId)
                ->first();

            if ($lead !== null) {
                return $lead;
            }
        }

        if ($contact->mobile_hash === null && $contact->email_hash === null) {
            return null;
        }

        return Lead::query()
            ->where('contact_id', $contact->getKey())
            ->where('loan_product_id', $product?->getKey())
            ->where('received_at', '>=', now()->subHours((int) config('fynnhub.intake.duplicate_window_hours')))
            ->latest('received_at')
            ->first();
    }

    private function createLead(IncomingLead $incoming, ?InboundMessage $message, Contact $contact, ?LoanProduct $product): IntakeResult
    {
        $source = $incoming->source;

        $lead = Lead::query()->create([
            'workspace_id' => $this->workspaceFor($incoming, $message),
            'reference' => $this->references->next(),
            'contact_id' => $contact->getKey(),
            'lead_source_id' => $source->getKey(),
            'loan_product_id' => $product?->getKey(),
            'channel' => $incoming->channel ?? $source->channel,
            'customer_name' => $incoming->name,
            'product_name' => $incoming->productName ?? $product?->name,
            'requested_amount' => $incoming->amount,
            'city' => $incoming->city,
            'state' => $incoming->state,
            'pincode' => $incoming->pincode,
            'employment_type' => $incoming->employmentType,
            'monthly_income' => $incoming->monthlyIncome,
            'company_name' => $incoming->companyName,
            'business_name' => $incoming->businessName,
            'extra' => $incoming->extra === [] ? null : $incoming->extra,
            'external_source_id' => $incoming->externalId,
            'website_lead_id' => $incoming->websiteLeadId,
            'meta_lead_id' => $incoming->metaLeadId,
            'distribution_status' => DistributionStatus::Pending,
            'submissions_count' => 1,
            'source_created_at' => $this->inAppTimezone($incoming->submittedAt),
            'received_at' => now(),
            'last_submission_at' => now(),
        ]);

        $lead->setRelation('contact', $contact);
        $this->usage->increment(UsageMeter::Leads);

        $submission = $this->createSubmission($lead, $incoming, $message, isDuplicate: false);

        $this->timeline->record($lead, StatusHistoryKind::Intake, 'Lead received from '.$source->name, null, 'received');

        $this->quality->apply($lead);
        $lead->save();

        return new IntakeResult($lead, $submission, created: true, deliveries: $this->route($lead, $source, $incoming->formType));
    }

    /**
     * Send a new lead to the LMS, hold it for review, or keep it back (and
     * flag it for review when someone can fix it).
     *
     * @return list<OutboundDelivery>
     */
    private function route(Lead $lead, LeadSource $source, ?string $formType): array
    {
        $decision = $this->policy->evaluate($lead, $source, $formType);

        if (! $decision->eligible) {
            $this->distributor->markNotDistributable($lead, (string) $decision->reason);

            $flag = $this->reviewer->flagReason($lead, (string) $decision->reason);

            if ($flag !== null) {
                $this->reviewer->flag($lead, $flag);
            }

            return [];
        }

        $hold = $this->reviewer->holdReason($lead, $source);

        if ($hold !== null) {
            $this->reviewer->hold($lead, $hold);

            return [];
        }

        return [$this->distributor->queue($lead)];
    }

    private function attachRepeat(Lead $lead, IncomingLead $incoming, ?InboundMessage $message, ?LoanProduct $product): IntakeResult
    {
        $submission = $this->createSubmission($lead, $incoming, $message, isDuplicate: true);
        $filled = $this->fillGaps($lead, $incoming, $product);

        $lead->forceFill([
            'submissions_count' => $lead->submissions_count + 1,
            'last_submission_at' => now(),
        ]);

        $this->quality->apply($lead);
        $lead->save();

        $this->timeline->record(
            $lead,
            StatusHistoryKind::Intake,
            'Repeat submission from '.$incoming->source->name,
            null,
            'repeat_submission',
            $filled === [] ? null : 'Details added: '.implode(', ', $filled),
        );

        return new IntakeResult($lead, $submission, created: false, deliveries: $this->routeRepeat($lead, $incoming));
    }

    /**
     * A repeat can make a held-back lead deliverable (a distributed source,
     * a valid mobile, a fresh consent). A lead a reviewer rejected stays
     * rejected; one waiting for review keeps waiting.
     *
     * @return list<OutboundDelivery>
     */
    private function routeRepeat(Lead $lead, IncomingLead $incoming): array
    {
        if ($lead->distribution_status !== DistributionStatus::NotDistributable || $lead->review_status === ReviewStatus::Rejected) {
            return [];
        }

        if (! $this->policy->evaluate($lead->load('contact'), $incoming->source, $incoming->formType)->eligible) {
            return [];
        }

        $hold = $this->reviewer->holdReason($lead, $incoming->source);

        if ($hold !== null) {
            $this->reviewer->hold($lead, $hold);

            return [];
        }

        $this->reviewer->resolveAutomatically($lead);

        return [$this->distributor->queue($lead)];
    }

    private function createSubmission(Lead $lead, IncomingLead $incoming, ?InboundMessage $message, bool $isDuplicate): LeadSubmission
    {
        $submission = $lead->submissions()->create([
            'lead_source_id' => $incoming->source->getKey(),
            'inbound_message_id' => $message?->getKey(),
            'external_id' => $incoming->externalId,
            'event' => $incoming->event,
            'form_type' => $incoming->formType,
            'form_name' => $incoming->formName,
            'is_duplicate' => $isDuplicate,
            'payload' => $incoming->snapshot,
            'submitted_at' => $this->inAppTimezone($incoming->submittedAt),
            'received_at' => now(),
        ]);

        $attribution = ClickIdentifiers::extract(array_filter($incoming->attribution, fn (mixed $value): bool => $value !== null && $value !== ''));

        if ($attribution !== []) {
            $submission->attribution()->create(['lead_id' => $lead->getKey(), ...$attribution]);
        }

        if ($incoming->consents !== []) {
            $this->consents->recordStatements($lead, $submission, $incoming->consents);
        }

        return $submission;
    }

    /**
     * Eloquent stores a date's wall-clock time without converting it, so a
     * source time with an offset (the website sends +05:30) is converted to
     * the application timezone first.
     */
    private function inAppTimezone(?CarbonImmutable $moment): ?CarbonImmutable
    {
        return $moment?->setTimezone((string) config('app.timezone'));
    }

    /**
     * Copy details the lead is missing from a repeat submission.
     *
     * @return list<string> the attributes that were filled
     */
    private function fillGaps(Lead $lead, IncomingLead $incoming, ?LoanProduct $product): array
    {
        $candidates = [
            'customer_name' => $incoming->name,
            'requested_amount' => $incoming->amount,
            'city' => $incoming->city,
            'state' => $incoming->state,
            'pincode' => $incoming->pincode,
            'employment_type' => $incoming->employmentType,
            'monthly_income' => $incoming->monthlyIncome,
            'company_name' => $incoming->companyName,
            'business_name' => $incoming->businessName,
            'website_lead_id' => $incoming->websiteLeadId,
            'meta_lead_id' => $incoming->metaLeadId,
        ];

        $filled = [];

        foreach ($candidates as $attribute => $value) {
            if (($value !== null && $value !== '') && blank($lead->getAttribute($attribute))) {
                $lead->setAttribute($attribute, $value);
                $filled[] = $attribute;
            }
        }

        if ($lead->loan_product_id === null && $product !== null) {
            $lead->loan_product_id = $product->getKey();
            $filled[] = 'loan_product_id';
        }

        return $filled;
    }
}
