<?php

namespace App\Services\Intake;

use App\Models\Contact;
use App\Support\BlindIndex;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Finds or creates the person behind a lead, by mobile number first and email
 * second. The contact row is locked for the rest of the intake transaction,
 * so two simultaneous submissions from one person are handled one at a time.
 */
class ContactResolver
{
    public function __construct(private BlindIndex $index) {}

    public function resolve(IncomingLead $incoming): Contact
    {
        $mobileHash = $this->index->mobile($incoming->mobile);
        $emailHash = $this->index->email($incoming->email);

        $contact = $this->find($mobileHash, $emailHash);

        if ($contact === null) {
            try {
                $contact = DB::transaction(fn (): Contact => Contact::query()->create([
                    'name' => $incoming->name,
                    'mobile' => $incoming->mobile,
                    'mobile_hash' => $mobileHash,
                    'mobile_last4' => $incoming->mobile === null ? null : substr($incoming->mobile, -4),
                    'email' => $incoming->email,
                    'email_hash' => $emailHash,
                ]));
            } catch (UniqueConstraintViolationException) {
                $contact = $this->find($mobileHash, $emailHash);
            }

            return $contact;
        }

        $contact->fill(array_filter([
            'name' => $incoming->name,
            'mobile' => $contact->mobile_hash === null ? $incoming->mobile : null,
            'mobile_hash' => $contact->mobile_hash === null ? $mobileHash : null,
            'mobile_last4' => $contact->mobile_hash === null && $incoming->mobile !== null ? substr($incoming->mobile, -4) : null,
            'email' => $contact->email_hash === null ? $incoming->email : null,
            'email_hash' => $contact->email_hash === null ? $emailHash : null,
        ], fn (mixed $value): bool => $value !== null && $value !== ''))->save();

        return $contact;
    }

    private function find(?string $mobileHash, ?string $emailHash): ?Contact
    {
        if ($mobileHash !== null) {
            $contact = Contact::query()->where('mobile_hash', $mobileHash)->lockForUpdate()->first();

            if ($contact !== null) {
                return $contact;
            }
        }

        if ($emailHash === null) {
            return null;
        }

        // An email-only contact can gain a mobile number; a contact with a
        // different mobile is a different person.
        return Contact::query()
            ->where('email_hash', $emailHash)
            ->when($mobileHash !== null, fn ($query) => $query->whereNull('mobile_hash'))
            ->latest('id')
            ->lockForUpdate()
            ->first();
    }
}
