<?php

namespace App\Services\Intake\Adapters;

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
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
 * Reads FynnHub's canonical partner format (v1), used by DSA partners,
 * referral tools and other third-party systems. Unlike the website format it
 * is validated strictly: a partner must send a valid mobile or email.
 */
class PartnerApiAdapter
{
    /**
     * @var list<string>
     */
    private const array AttributionFields = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'page_url', 'referrer',
        'campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'form_id', 'form_name',
        ...ClickIdentifiers::Keys,
    ];

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException
     */
    public function toIncomingLead(array $payload, LeadSource $source): IncomingLead
    {
        $validator = Validator::make($payload, [
            'external_id' => ['required', 'string', 'max:191'],
            'event' => ['nullable', 'string', Rule::in(['lead.created', 'lead.updated'])],
            'submitted_at' => ['nullable', 'date'],
            'form_type' => ['nullable', 'string', 'max:100'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:150'],
            'customer.mobile' => ['nullable', 'string', 'max:30', 'required_without:customer.email'],
            'customer.email' => ['nullable', 'email', 'max:191', 'required_without:customer.mobile'],
            'customer.city' => ['nullable', 'string', 'max:100'],
            'customer.state' => ['nullable', 'string', 'max:100'],
            'customer.pincode' => ['nullable', 'regex:/^\d{6}$/'],
            'customer.employment_type' => ['nullable', 'string', 'max:40'],
            'customer.monthly_income' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'customer.company_name' => ['nullable', 'string', 'max:191'],
            'customer.business_name' => ['nullable', 'string', 'max:191'],
            'loan' => ['nullable', 'array'],
            'loan.product' => ['nullable', 'string', 'max:150'],
            'loan.amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'attribution' => ['nullable', 'array'],
            'attribution.*' => ['nullable', 'string', 'max:2048'],
            'consent' => ['nullable', 'array'],
            'consent.given' => ['nullable', 'boolean'],
            'consent.text' => ['nullable', 'string', 'max:2000'],
            'consent.captured_at' => ['nullable', 'date'],
            'consent.marketing' => ['nullable', 'boolean'],
            'consent.marketing_text' => ['nullable', 'string', 'max:2000'],
            'consent.ad_measurement' => ['nullable', 'boolean'],
            'consent.ad_measurement_text' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $validator->after(function ($validator) use ($payload): void {
            $mobile = Arr::get($payload, 'customer.mobile');

            if (is_string($mobile) && $mobile !== '' && PhoneNumber::normalise($mobile) === null) {
                $validator->errors()->add('customer.mobile', 'The customer mobile must be a valid 10-digit Indian mobile number.');
            }
        });

        $validator->validate();

        $customer = (array) $payload['customer'];

        return new IncomingLead(
            source: $source,
            name: trim((string) $customer['name']),
            mobile: PhoneNumber::normalise($customer['mobile'] ?? null),
            rawMobile: $customer['mobile'] ?? null,
            email: isset($customer['email']) ? Str::lower(trim((string) $customer['email'])) : null,
            product: Arr::get($payload, 'loan.product'),
            productName: null,
            amount: is_numeric(Arr::get($payload, 'loan.amount')) ? (float) Arr::get($payload, 'loan.amount') : null,
            city: $customer['city'] ?? null,
            state: $customer['state'] ?? null,
            pincode: $customer['pincode'] ?? null,
            employmentType: $customer['employment_type'] ?? null,
            monthlyIncome: is_numeric($customer['monthly_income'] ?? null) ? (float) $customer['monthly_income'] : null,
            companyName: $customer['company_name'] ?? null,
            businessName: $customer['business_name'] ?? null,
            externalId: (string) $payload['external_id'],
            event: (string) ($payload['event'] ?? 'lead.created'),
            formType: $payload['form_type'] ?? null,
            submittedAt: Timestamp::parse($payload['submitted_at'] ?? null),
            message: $payload['notes'] ?? null,
            attribution: Arr::only((array) ($payload['attribution'] ?? []), self::AttributionFields),
            extra: array_filter([
                'consent_given' => Arr::get($payload, 'consent.given'),
                'consent_captured_at' => Arr::get($payload, 'consent.captured_at'),
            ], fn (mixed $value): bool => $value !== null),
            snapshot: $payload,
            consents: $this->consents($payload),
        );
    }

    /**
     * A `consent.given` of yes or no (true, false, 1, 0, "1" or "0") is
     * the customer's answer to being contacted about this enquiry, with the
     * wording they were shown; `consent.marketing` their separate answer to
     * marketing messages; `consent.ad_measurement` their answer to having
     * their progress reported to ad platforms.
     *
     * @param  array<string, mixed>  $payload
     * @return list<ConsentStatement>
     */
    private function consents(array $payload): array
    {
        $capturedAt = Timestamp::parse(Arr::get($payload, 'consent.captured_at'));
        $answers = [
            [ConsentPurpose::LeadContact, ConsentStatement::yesOrNo(Arr::get($payload, 'consent.given')), Arr::get($payload, 'consent.text')],
            [ConsentPurpose::Marketing, ConsentStatement::yesOrNo(Arr::get($payload, 'consent.marketing')), Arr::get($payload, 'consent.marketing_text')],
            [ConsentPurpose::AdMeasurement, ConsentStatement::yesOrNo(Arr::get($payload, 'consent.ad_measurement')), Arr::get($payload, 'consent.ad_measurement_text')],
        ];

        return array_values(array_map(
            fn (array $answer): ConsentStatement => new ConsentStatement(
                purpose: $answer[0],
                status: $answer[1] ? ConsentStatus::Granted : ConsentStatus::Denied,
                source: ConsentSource::PartnerApi,
                wording: $answer[2],
                capturedAt: $capturedAt,
            ),
            array_filter($answers, fn (array $answer): bool => $answer[1] !== null),
        ));
    }
}
