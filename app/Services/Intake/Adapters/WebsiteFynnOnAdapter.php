<?php

namespace App\Services\Intake\Adapters;

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\LeadChannel;
use App\Models\LeadSource;
use App\Services\Consent\ConsentStatement;
use App\Services\Intake\IncomingLead;
use App\Support\ClickIdentifiers;
use App\Support\PhoneNumber;
use App\Support\Timestamp;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Reads the website's FynnOn lead payload (schema v1), unchanged from what
 * the website's app/Modules/FynnOn module already sends.
 *
 * Validation is structural only: a lead with a malformed mobile number or
 * email is still accepted (and kept out of the LMS) rather than lost.
 */
class WebsiteFynnOnAdapter
{
    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException
     */
    public function toIncomingLead(array $payload, LeadSource $source): IncomingLead
    {
        $validator = Validator::make($payload, [
            'schema_version' => ['required'],
            'event' => ['required', 'string', Rule::in(['lead.created', 'lead.reopened', 'lead.updated'])],
            'reference' => ['required', 'string', 'max:191'],
            'source' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'source_label' => ['nullable', 'string', 'max:150'],
            'submitted_at' => ['nullable', 'date'],
            'contact' => ['required', 'array'],
            'contact.name' => ['nullable', 'string', 'max:150'],
            'contact.mobile' => ['nullable', 'string', 'max:30', 'required_without:contact.email'],
            'contact.email' => ['nullable', 'string', 'max:191', 'required_without:contact.mobile'],
            'contact.mobile_verified' => ['nullable', 'boolean'],
            'loan' => ['nullable', 'array'],
            'loan.product' => ['nullable', 'string', 'max:150'],
            'loan.product_slug' => ['nullable', 'string', 'max:150'],
            'loan.amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'loan.lender' => ['nullable', 'string', 'max:150'],
            'form' => ['nullable', 'array'],
            'form.type' => ['nullable', 'string', 'max:100'],
            'form.placement' => ['nullable', 'string', 'max:191'],
            'form.channel' => ['nullable', 'string', 'max:100'],
            'form.message' => ['nullable', 'string', 'max:5000'],
            'attribution' => ['nullable', 'array'],
            'attribution.*' => ['nullable', 'string', 'max:2048'],
            'status' => ['nullable', 'string', 'max:60'],
            'repeat_submissions' => ['nullable', 'integer', 'min:0'],
            'consent' => ['nullable', 'array'],
            'consent.ad_measurement' => ['nullable', 'boolean'],
            'consent.ad_measurement_text' => ['nullable', 'string', 'max:2000'],
            'consent.captured_at' => ['nullable', 'date'],
        ]);

        $validator->after(function ($validator) use ($payload): void {
            $version = (string) ($payload['schema_version'] ?? '');

            if ($version !== '' && ! in_array($version, (array) config('fynnhub.intake.website_schema_versions'), true)) {
                $validator->errors()->add('schema_version', "Schema version {$version} is not supported.");
            }
        });

        $validator->validate();

        $rawMobile = Arr::get($payload, 'contact.mobile');
        $mobile = PhoneNumber::normalise(is_string($rawMobile) ? $rawMobile : null);
        $email = $this->email(Arr::get($payload, 'contact.email'));
        $reference = (string) $payload['reference'];

        return new IncomingLead(
            source: $source,
            name: $this->text(Arr::get($payload, 'contact.name')),
            mobile: $mobile,
            rawMobile: is_string($rawMobile) ? $rawMobile : null,
            email: $email,
            product: $this->text(Arr::get($payload, 'loan.product_slug')) ?? $this->text(Arr::get($payload, 'loan.product')),
            productName: $this->text(Arr::get($payload, 'loan.product')),
            amount: is_numeric(Arr::get($payload, 'loan.amount')) ? (float) Arr::get($payload, 'loan.amount') : null,
            externalId: $reference,
            event: (string) $payload['event'],
            formType: (string) $payload['source'],
            formName: $this->text($payload['source_label'] ?? null),
            submittedAt: Timestamp::parse($payload['submitted_at'] ?? null),
            message: $this->text(Arr::get($payload, 'form.message')),
            channel: LeadChannel::Website,
            websiteLeadId: $reference,
            attribution: $this->attribution((array) ($payload['attribution'] ?? [])),
            extra: array_filter([
                'mobile_verified' => (bool) Arr::get($payload, 'contact.mobile_verified', false),
                'mobile_invalid' => $rawMobile !== null && $rawMobile !== '' && $mobile === null ? true : null,
                'email_invalid' => filled(Arr::get($payload, 'contact.email')) && $email === null ? true : null,
                'website_status' => $payload['status'] ?? null,
                'repeat_submissions' => $payload['repeat_submissions'] ?? null,
                'bureau' => $payload['bureau'] ?? null,
                'otp_purpose' => $payload['otp_purpose'] ?? null,
                'lender' => Arr::get($payload, 'loan.lender'),
                'form_placement' => Arr::get($payload, 'form.placement'),
                'form_channel' => Arr::get($payload, 'form.channel'),
                'application_submitted_at' => $payload['submitted_at_application'] ?? null,
            ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== false),
            snapshot: $payload,
            consents: $this->consents($payload),
        );
    }

    /**
     * The UTM tags, pages and ad click identifiers the website captured;
     * the identifiers are checked when the lead is saved.
     *
     * @param  array<string, mixed>  $attribution
     * @return array<string, ?string>
     */
    private function attribution(array $attribution): array
    {
        $fields = ['page_url', 'page_path', 'referrer', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', ...ClickIdentifiers::Keys];

        return collect($fields)
            ->mapWithKeys(fn (string $field): array => [$field => $this->text($attribution[$field] ?? null, in_array($field, ['page_url', 'referrer', 'fbclid', 'fbc'], true) ? 2048 : 255)])
            ->all();
    }

    /**
     * The website asks about one consent itself: `consent.ad_measurement`,
     * the person's answer to having their progress reported to the ad
     * platforms, with the wording they were shown.
     *
     * @param  array<string, mixed>  $payload
     * @return list<ConsentStatement>
     */
    private function consents(array $payload): array
    {
        $answer = ConsentStatement::yesOrNo(Arr::get($payload, 'consent.ad_measurement'));

        if ($answer === null) {
            return [];
        }

        return [new ConsentStatement(
            purpose: ConsentPurpose::AdMeasurement,
            status: $answer ? ConsentStatus::Granted : ConsentStatus::Denied,
            source: ConsentSource::Website,
            wording: $this->text(Arr::get($payload, 'consent.ad_measurement_text'), 2000),
            capturedAt: Timestamp::parse(Arr::get($payload, 'consent.captured_at')),
        )];
    }

    private function email(mixed $value): ?string
    {
        $email = is_string($value) ? Str::lower(trim($value)) : '';

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    private function text(mixed $value, int $limit = 255): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : Str::limit($text, $limit, '');
    }
}
