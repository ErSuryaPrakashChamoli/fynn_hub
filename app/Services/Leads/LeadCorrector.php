<?php

namespace App\Services\Leads;

use App\Enums\DeliveryTarget;
use App\Enums\StatusHistoryKind;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\BlindIndex;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lets a reviewer correct a lead's name, mobile or email before it goes to
 * the LMS. A corrected mobile or email links the lead to the person it
 * belongs to (found by blind index, or created). Once the LMS has the lead,
 * its details change only in the LMS.
 */
class LeadCorrector
{
    public function __construct(
        private BlindIndex $index,
        private LeadQualityScorer $quality,
        private LeadTimeline $timeline,
        private AuditLogger $audit,
    ) {}

    public function canCorrect(Lead $lead): bool
    {
        return ! $lead->deliveries()->where('target', DeliveryTarget::Lms)->exists();
    }

    /**
     * @param  array{customer_name?: ?string, mobile?: ?string, email?: ?string}  $details  blank values are left unchanged
     *
     * @throws ValidationException
     */
    public function correct(Lead $lead, array $details, User $user): Lead
    {
        if (! $this->canCorrect($lead)) {
            throw ValidationException::withMessages(['lead' => 'This lead is already in the LMS. Correct it there.']);
        }

        $name = filled($details['customer_name'] ?? null) ? Str::limit(trim((string) $details['customer_name']), 150, '') : null;
        $rawMobile = filled($details['mobile'] ?? null) ? (string) $details['mobile'] : null;
        $mobile = PhoneNumber::normalise($rawMobile);
        $email = filled($details['email'] ?? null) ? Str::lower(trim((string) $details['email'])) : null;

        if ($rawMobile !== null && $mobile === null) {
            throw ValidationException::withMessages(['mobile' => 'Enter a valid 10-digit Indian mobile number.']);
        }

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['email' => 'Enter a valid email address.']);
        }

        $changed = array_keys(array_filter(['customer_name' => $name, 'mobile' => $mobile, 'email' => $email], fn (?string $value): bool => $value !== null));

        if ($changed === []) {
            throw ValidationException::withMessages(['customer_name' => 'Enter at least one detail to correct.']);
        }

        return DB::transaction(function () use ($lead, $name, $mobile, $email, $changed, $user): Lead {
            $lead->loadMissing('contact');

            $contact = $mobile === null ? $lead->contact : $this->contactForMobile($lead->contact, $mobile, $name ?? $lead->customer_name);

            if ($email !== null) {
                $contact->forceFill(['email' => $email, 'email_hash' => $this->index->email($email)]);
            }

            if ($name !== null) {
                $contact->name = $name;
            }

            $contact->save();
            $lead->contact()->associate($contact);

            if ($name !== null) {
                $lead->customer_name = $name;
            }

            $this->quality->apply($lead);
            $lead->save();

            $this->timeline->record($lead, StatusHistoryKind::Intake, 'Details corrected', null, 'corrected', 'Corrected: '.implode(', ', $changed));
            $this->audit->log('lead.corrected', "Details of lead {$lead->reference} corrected", $lead, ['fields' => $changed], $user);

            return $lead;
        });
    }

    /**
     * The person a corrected mobile belongs to: whoever already has it, else
     * the lead's own contact when it has no valid mobile yet, else a new
     * person (the old contact keeps its other leads).
     */
    private function contactForMobile(Contact $current, string $mobile, ?string $name): Contact
    {
        $hash = $this->index->mobile($mobile);
        $owner = Contact::query()->where('mobile_hash', $hash)->lockForUpdate()->first();

        if ($owner !== null) {
            return $owner;
        }

        $attributes = ['mobile' => $mobile, 'mobile_hash' => $hash, 'mobile_last4' => substr($mobile, -4)];

        if ($current->mobile_hash === null) {
            return $current->forceFill($attributes);
        }

        return new Contact(['name' => $name, ...$attributes]);
    }
}
