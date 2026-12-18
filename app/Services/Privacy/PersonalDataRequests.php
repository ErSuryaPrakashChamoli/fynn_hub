<?php

namespace App\Services\Privacy;

use App\Enums\DeliveryStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\PoolEntryStatus;
use App\Enums\SkipReason;
use App\Enums\StatusHistoryKind;
use App\Enums\WorkflowRunStatus;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\EmailFeedbackEvent;
use App\Models\EmailSuppression;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadImportRow;
use App\Models\LeadPoolEntry;
use App\Models\LeadStatusChange;
use App\Models\LeadSubmission;
use App\Models\MarketingClick;
use App\Models\MarketingMessage;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A person's rights over their data (India's DPDP Act 2023, and the GDPR
 * where it applies): a copy of everything FynnHub holds about them, and
 * erasure. Erasure keeps the contact and its leads, so counts and reports
 * stay whole, but clears every detail that identifies the person and all
 * that they or their forms sent, and stops anything still pending for
 * them. A person's leads can sit under several clients, so only members
 * who see every client handle these requests. Copies held by the LMS, the
 * website and ad platforms must be erased there. A suppressed email
 * address keeps only its keyed hash, so it is still never emailed; the
 * masked address and the mail servers' messages about it go.
 */
class PersonalDataRequests
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Everything held about the person, readable by them.
     *
     * @return array{exported_at: string, organization: ?string, person: array<string, mixed>, enquiries: list<array<string, mixed>>, consents: list<array<string, mixed>>, messages: list<array<string, mixed>>, email_suppression: ?array<string, mixed>}
     */
    public function export(Contact $contact, User $actor): array
    {
        $this->ensureSeesEveryClient();
        $leads = $this->leads($contact)->load(['source', 'submissions', 'attributions', 'statusChanges']);

        $data = [
            'exported_at' => now()->toIso8601String(),
            'organization' => TenantContext::organization()?->name,
            'person' => [
                'name' => $contact->name,
                'mobile' => $contact->mobile,
                'email' => $contact->email,
                'erased_at' => $contact->erased_at?->toIso8601String(),
            ],
            'enquiries' => $leads->map(fn (Lead $lead): array => [
                'reference' => $lead->reference,
                'received_at' => $lead->received_at?->toIso8601String(),
                'source' => $lead->source?->name,
                'product' => $lead->product_name,
                'requested_amount' => $lead->requested_amount,
                'details' => [
                    'name' => $lead->customer_name,
                    'city' => $lead->city,
                    'state' => $lead->state,
                    'pincode' => $lead->pincode,
                    'employment_type' => $lead->employment_type,
                    'monthly_income' => $lead->monthly_income,
                    'company_name' => $lead->company_name,
                    'business_name' => $lead->business_name,
                    'other' => $lead->extra,
                ],
                'status' => $lead->lms_status_label,
                'forms_submitted' => $lead->submissions->map(fn (LeadSubmission $submission): array => [
                    'submitted_at' => ($submission->submitted_at ?? $submission->received_at)?->toIso8601String(),
                    'form' => $submission->form_name,
                    'answers' => $submission->payload,
                ])->values()->all(),
                'how_it_reached_us' => $lead->attributions->map(fn (LeadAttribution $attribution): array => array_filter([
                    'platform' => $attribution->platform,
                    'campaign' => $attribution->campaign_name ?? $attribution->utm_campaign,
                    'utm_source' => $attribution->utm_source,
                    'utm_medium' => $attribution->utm_medium,
                    'page' => $attribution->page_url,
                    'referrer' => $attribution->referrer,
                    'ad_click_ids' => $attribution->click_ids,
                ], fn (mixed $value): bool => $value !== null))->values()->all(),
                'history' => $lead->statusChanges->sortBy('occurred_at')->map(fn (LeadStatusChange $change): array => [
                    'at' => $change->occurred_at?->toIso8601String(),
                    'what' => $change->label,
                    'note' => $change->description,
                ])->values()->all(),
            ])->values()->all(),
            'consents' => ConsentRecord::query()
                ->where('contact_id', $contact->getKey())
                ->orderBy('captured_at')
                ->get()
                ->map(fn (ConsentRecord $consent): array => [
                    'purpose' => $consent->purpose->value,
                    'channel' => $consent->channel->value,
                    'status' => $consent->status->value,
                    'source' => $consent->source->value,
                    'wording' => $consent->wording,
                    'given_at' => $consent->captured_at?->toIso8601String(),
                ])->values()->all(),
            'messages' => MarketingMessage::query()
                ->where('contact_id', $contact->getKey())
                ->with(['clicks' => fn ($query) => $query->orderBy('clicked_at')])
                ->orderBy('id')
                ->get()
                ->map(fn (MarketingMessage $message): array => [
                    'channel' => $message->channel->value,
                    'purpose' => $message->purpose->value,
                    'to' => $message->recipient,
                    'status' => $message->status->value,
                    'sent_at' => $message->sent_at?->toIso8601String(),
                    'reported_by_mail_server' => $message->feedback?->value,
                    'delivered_at' => $message->delivered_at?->toIso8601String(),
                    'read_at' => $message->read_at?->toIso8601String(),
                    'replied_at' => $message->replied_at?->toIso8601String(),
                    'links_followed' => $message->clicks->map(fn (MarketingClick $click): array => [
                        'link' => $click->url,
                        'at' => $click->clicked_at->toIso8601String(),
                    ])->values()->all(),
                ])->values()->all(),
            'email_suppression' => $this->suppression($contact),
        ];

        $this->audit->log('contact.data_exported', 'Personal data exported for '.$this->references($leads), $contact, ['leads' => $leads->count()], $actor);

        return $data;
    }

    /**
     * Erases the person's data and stops what is still pending for them.
     *
     * @return array{leads: list<string>, lms_records: list<string>, deliveries_cancelled: int, messages_cancelled: int, workflows_stopped: int}
     *
     * @throws ValidationException
     */
    public function erase(Contact $contact, User $actor, string $reason): array
    {
        $this->ensureSeesEveryClient();
        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Say why the data is erased, for example "Asked by email on 12 Dec".']);
        }

        return DB::transaction(function () use ($contact, $actor, $reason): array {
            $locked = Contact::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isErased()) {
                throw ValidationException::withMessages(['contact' => 'This person\'s data was already erased.']);
            }

            return $this->clear($locked, $reason, $actor);
        });
    }

    /**
     * Erases a person whose retention period is over (see
     * PersonalDataRetention). Their contact is locked first, as a new
     * enquiry locks it, and left alone when it is no longer due.
     *
     * @param  Closure(Contact): bool  $isDue
     * @return array{leads: list<string>, lms_records: list<string>, deliveries_cancelled: int, messages_cancelled: int, workflows_stopped: int}|null
     */
    public function expire(Contact $contact, string $reason, Closure $isDue): ?array
    {
        return DB::transaction(function () use ($contact, $reason, $isDue): ?array {
            $locked = Contact::query()->whereKey($contact->getKey())->lockForUpdate()->first();

            return $locked !== null && $isDue($locked) ? $this->clear($locked, $reason, null) : null;
        });
    }

    /**
     * @param  ?User  $actor  null when the retention period erases
     * @return array{leads: list<string>, lms_records: list<string>, deliveries_cancelled: int, messages_cancelled: int, workflows_stopped: int}
     */
    private function clear(Contact $contact, string $reason, ?User $actor): array
    {
        $leads = $this->leads($contact)->load('lmsState');
        $leadIds = $leads->modelKeys();
        $lmsRecords = $leads
            ->map(fn (Lead $lead): ?string => $lead->lmsState?->lms_lead_id ?? $lead->lms_record_id)
            ->filter()
            ->values()
            ->all();

        if ($contact->email_hash !== null) {
            EmailSuppression::query()->where('email_hash', $contact->email_hash)->update(['masked_email' => null, 'detail' => null]);
            EmailFeedbackEvent::query()->where('email_hash', $contact->email_hash)->update(['detail' => null]);
        }

        $contact->forceFill([
            'name' => null, 'mobile' => null, 'mobile_hash' => null, 'mobile_last4' => null,
            'email' => null, 'email_hash' => null, 'erased_at' => now(),
        ])->save();

        Lead::query()->whereKey($leadIds)->update([
            'customer_name' => null, 'city' => null, 'state' => null, 'pincode' => null,
            'employment_type' => null, 'monthly_income' => null, 'company_name' => null,
            'business_name' => null, 'extra' => null, 'review_note' => null,
            'external_source_id' => null, 'website_lead_id' => null, 'meta_lead_id' => null,
        ]);
        LeadSubmission::query()->whereIn('lead_id', $leadIds)->update(['payload' => null]);
        LeadAttribution::query()->whereIn('lead_id', $leadIds)->update(['page_url' => null, 'referrer' => null, 'click_ids' => null]);
        LeadStatusChange::query()->whereIn('lead_id', $leadIds)->update(['description' => null]);
        LeadImportRow::query()->whereIn('lead_id', $leadIds)->update(['values' => null]);
        InboundMessage::query()->whereIn('lead_id', $leadIds)->update([
            'body' => null, 'headers' => null, 'ip_address' => null, 'response_body' => null, 'body_pruned_at' => now(),
        ]);
        ConsentRecord::query()
            ->where(fn ($query) => $query->where('contact_id', $contact->getKey())->orWhereIn('lead_id', $leadIds))
            ->update(['evidence' => null]);

        $deliveriesCancelled = OutboundDelivery::query()
            ->whereIn('lead_id', $leadIds)
            ->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Retrying, DeliveryStatus::Failed])
            ->update(['status' => DeliveryStatus::Cancelled, 'next_attempt_at' => null, 'completed_at' => now()]);
        OutboundDelivery::query()->whereIn('lead_id', $leadIds)->update(['payload' => null, 'response_body' => null]);

        $messagesCancelled = MarketingMessage::query()
            ->where('contact_id', $contact->getKey())
            ->where('status', MarketingMessageStatus::Queued)
            ->update(['status' => MarketingMessageStatus::Skipped, 'skip_reason' => SkipReason::Cancelled]);
        MarketingMessage::query()->where('contact_id', $contact->getKey())->update(['recipient' => null]);
        MarketingClick::query()
            ->whereIn('marketing_message_id', MarketingMessage::query()->where('contact_id', $contact->getKey())->select('id'))
            ->update(['url' => '']);

        $workflowsStopped = WorkflowRun::query()
            ->whereIn('lead_id', $leadIds)
            ->where('status', WorkflowRunStatus::Active)
            ->update(['status' => WorkflowRunStatus::Stopped, 'end_reason' => 'Personal data erased', 'next_run_at' => null, 'finished_at' => now()]);
        LeadPoolEntry::query()
            ->whereIn('lead_id', $leadIds)
            ->where('status', PoolEntryStatus::Open)
            ->update(['status' => PoolEntryStatus::Withdrawn, 'closed_at' => now()]);
        $this->deleteNotifications($leads);

        foreach ($leads as $lead) {
            $lead->statusChanges()->create([
                'kind' => StatusHistoryKind::Intake,
                'to_value' => 'erased',
                'label' => 'Personal data erased',
                'description' => $actor === null ? $reason : null,
                'user_id' => $actor?->getKey(),
                'occurred_at' => now(),
            ]);
        }

        $summary = [
            'leads' => $leads->pluck('reference')->values()->all(),
            'lms_records' => $lmsRecords,
            'deliveries_cancelled' => $deliveriesCancelled,
            'messages_cancelled' => $messagesCancelled,
            'workflows_stopped' => $workflowsStopped,
        ];

        $this->audit->log('contact.erased', 'Personal data erased for '.$this->references($leads), $contact, [...$summary, 'reason' => $reason], $actor);

        return $summary;
    }

    /**
     * Whether the person's email address is suppressed, and why.
     *
     * @return array{status: string, reason: string, since: ?string, lifted_at: ?string}|null
     */
    private function suppression(Contact $contact): ?array
    {
        $suppression = $contact->email_hash === null ? null : EmailSuppression::query()->where('email_hash', $contact->email_hash)->first();

        return $suppression === null ? null : [
            'status' => $suppression->isActive() ? 'not emailed' : 'emailed again',
            'reason' => $suppression->reason->value,
            'since' => $suppression->suppressed_at?->toIso8601String(),
            'lifted_at' => $suppression->lifted_at?->toIso8601String(),
        ];
    }

    /**
     * @return Collection<int, Lead>
     */
    private function leads(Contact $contact): Collection
    {
        return Lead::query()->where('contact_id', $contact->getKey())->orderBy('id')->get();
    }

    /**
     * A workflow's notification to a team member names the customer, under
     * a title that ends with the lead's reference. They are looked up before
     * they are deleted, so that the delete locks no others.
     *
     * @param  Collection<int, Lead>  $leads
     */
    private function deleteNotifications(Collection $leads): void
    {
        foreach ($leads as $lead) {
            $ids = DatabaseNotification::query()->where('data', 'like', '%'.$lead->reference.'"%')->pluck('id');
            DatabaseNotification::query()->whereKey($ids)->delete();
        }
    }

    /**
     * @param  Collection<int, Lead>  $leads
     */
    private function references(Collection $leads): string
    {
        return $leads->isEmpty() ? 'a contact with no leads' : 'lead '.$leads->pluck('reference')->implode(', ');
    }

    /**
     * @throws ValidationException
     */
    private function ensureSeesEveryClient(): void
    {
        if (TenantContext::workspaceIds() !== null) {
            throw ValidationException::withMessages(['contact' => 'Only a member who sees every client can handle a privacy request: the person may have enquired with several.']);
        }
    }
}
