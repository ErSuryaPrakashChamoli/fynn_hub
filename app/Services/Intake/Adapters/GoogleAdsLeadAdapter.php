<?php

namespace App\Services\Intake\Adapters;

use App\Enums\LeadChannel;
use App\Models\LeadSource;
use App\Models\SourceFieldMapping;
use App\Services\Intake\IncomingLead;
use App\Support\AmountParser;
use App\Support\PhoneNumber;
use App\Support\Timestamp;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reads a Google Ads lead form webhook lead: `lead_id`, the answers in
 * `user_column_data` (one `column_id` and `string_value` each) and the
 * campaign it came from. Google's standard columns are mapped
 * automatically; custom questions use the source's field mappings.
 *
 * Like Meta leads, a Google lead is accepted even when details are missing
 * or invalid: Google does not resend a lead it was refused, so the review
 * queue flags it instead of the lead being lost.
 */
class GoogleAdsLeadAdapter
{
    /**
     * Google's standard column IDs and the FynnHub fields they fill.
     * The work email and phone are used only when the personal ones are
     * missing.
     *
     * @var array<string, string>
     */
    private const array DefaultMappings = [
        'FULL_NAME' => 'name',
        'FIRST_NAME' => 'first_name',
        'LAST_NAME' => 'last_name',
        'PHONE_NUMBER' => 'mobile',
        'EMAIL' => 'email',
        'CITY' => 'city',
        'REGION' => 'state',
        'POSTAL_CODE' => 'pincode',
        'COMPANY_NAME' => 'company_name',
        'PRODUCT' => 'product',
        'SERVICE' => 'product',
        'WORK_PHONE' => 'mobile',
        'WORK_EMAIL' => 'email',
    ];

    /**
     * Columns read after every other column, so they only fill gaps.
     *
     * @var list<string>
     */
    private const array FallbackColumns = ['WORK_PHONE', 'WORK_EMAIL', 'SERVICE'];

    /**
     * Payload fields kept with the submission besides the answers.
     *
     * @var list<string>
     */
    private const array SnapshotFields = [
        'lead_id', 'api_version', 'form_id', 'campaign_id', 'adgroup_id', 'creative_id', 'asset_group_id',
        'gcl_id', 'lead_stage', 'lead_submit_time', 'lead_source', 'is_test',
    ];

    /**
     * @param  array<string, mixed>  $payload  the webhook body without `google_key`
     *
     * @throws ValidationException
     */
    public function toIncomingLead(array $payload, LeadSource $source): IncomingLead
    {
        Validator::make($payload, [
            'lead_id' => ['required', 'string', 'max:191'],
            'user_column_data' => ['nullable', 'array', 'max:100'],
        ])->validate();

        $answers = $this->answers((array) ($payload['user_column_data'] ?? []));
        $mapped = $this->map($answers, $source);

        $name = $mapped['name'] ?? trim(($mapped['first_name'] ?? '').' '.($mapped['last_name'] ?? ''));
        $rawMobile = $mapped['mobile'] ?? null;
        $email = isset($mapped['email']) ? Str::lower($mapped['email']) : null;
        $leadId = (string) $payload['lead_id'];

        return new IncomingLead(
            source: $source,
            name: $name === '' ? null : Str::limit($name, 150, ''),
            mobile: PhoneNumber::normalise($rawMobile),
            rawMobile: $rawMobile,
            email: filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email,
            product: $mapped['product'] ?? null,
            productName: $mapped['product'] ?? null,
            amount: AmountParser::parse($mapped['amount'] ?? null),
            city: isset($mapped['city']) ? Str::limit($mapped['city'], 100, '') : null,
            state: isset($mapped['state']) ? Str::limit($mapped['state'], 100, '') : null,
            pincode: isset($mapped['pincode']) && preg_match('/^\d{6}$/', $mapped['pincode']) === 1 ? $mapped['pincode'] : null,
            employmentType: isset($mapped['employment_type']) ? Str::limit($mapped['employment_type'], 40, '') : null,
            monthlyIncome: AmountParser::parse($mapped['monthly_income'] ?? null),
            companyName: isset($mapped['company_name']) ? Str::limit($mapped['company_name'], 191, '') : null,
            businessName: isset($mapped['business_name']) ? Str::limit($mapped['business_name'], 191, '') : null,
            externalId: $leadId,
            event: 'lead.created',
            formType: $this->identifier($payload['form_id'] ?? null),
            submittedAt: Timestamp::parse($payload['lead_submit_time'] ?? null),
            message: $mapped['message'] ?? null,
            channel: LeadChannel::GoogleAds,
            attribution: [
                'platform' => 'google_ads',
                'campaign_id' => $this->identifier($payload['campaign_id'] ?? null),
                'adset_id' => $this->identifier($payload['adgroup_id'] ?? null),
                'ad_id' => $this->identifier($payload['creative_id'] ?? null),
                'form_id' => $this->identifier($payload['form_id'] ?? null),
                'utm_source' => $mapped['utm_source'] ?? null,
                'utm_medium' => $mapped['utm_medium'] ?? null,
                'utm_campaign' => $mapped['utm_campaign'] ?? null,
                'gclid' => is_string($payload['gcl_id'] ?? null) ? $payload['gcl_id'] : null,
            ],
            extra: array_filter([
                'gclid' => is_string($payload['gcl_id'] ?? null) ? Str::limit($payload['gcl_id'], 255, '') : null,
                'asset_group_id' => $this->identifier($payload['asset_group_id'] ?? null),
                'google_lead_stage' => is_string($payload['lead_stage'] ?? null) ? Str::limit($payload['lead_stage'], 50, '') : null,
                'google_lead_source' => is_string($payload['lead_source'] ?? null) ? Str::limit($payload['lead_source'], 50, '') : null,
            ]),
            snapshot: [...Arr::only($payload, self::SnapshotFields), 'answers' => $answers],
        );
    }

    /**
     * Whether Google marked the lead as a test ("Send test data").
     *
     * @param  array<string, mixed>  $payload
     */
    public static function isTest(array $payload): bool
    {
        return filter_var($payload['is_test'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Answers by column ID, upper-cased. A column without an ID falls back
     * to its (deprecated) name.
     *
     * @param  array<int, mixed>  $columns
     * @return array<string, string>
     */
    private function answers(array $columns): array
    {
        $answers = [];

        foreach ($columns as $column) {
            if (! is_array($column)) {
                continue;
            }

            $key = $column['column_id'] ?? $column['column_name'] ?? null;
            $value = $column['string_value'] ?? null;

            if (! is_scalar($key) || ! is_scalar($value) || trim((string) $key) === '') {
                continue;
            }

            $answers[Str::upper(Str::limit(trim((string) $key), 150, ''))] = Str::limit(trim((string) $value), 1000, '');
        }

        return $answers;
    }

    /**
     * @param  array<string, string>  $answers
     * @return array<string, string>
     */
    private function map(array $answers, LeadSource $source): array
    {
        $configured = SourceFieldMapping::query()
            ->where('lead_source_id', $source->getKey())
            ->whereNull('meta_lead_form_id')
            ->get()
            ->mapWithKeys(fn (SourceFieldMapping $mapping): array => [Str::upper($mapping->external_field) => $mapping->target_field]);

        // `+` keeps numeric column IDs as they are; a spread would renumber them.
        $ordered = Arr::except($answers, self::FallbackColumns) + Arr::only($answers, self::FallbackColumns);

        $mapped = [];

        foreach ($ordered as $key => $value) {
            $target = $configured[$key] ?? self::DefaultMappings[$key] ?? null;

            if ($target === null || $target === 'ignore' || $value === '' || isset($mapped[$target])) {
                continue;
            }

            $mapped[$target] = $value;
        }

        return $mapped;
    }

    /**
     * Google sends IDs as 64-bit integers; 0 means "not applicable".
     */
    private function identifier(mixed $value): ?string
    {
        if (! is_int($value) && ! (is_string($value) && preg_match('/^\d{1,30}$/', $value) === 1)) {
            return null;
        }

        return (string) $value === '0' ? null : (string) $value;
    }
}
