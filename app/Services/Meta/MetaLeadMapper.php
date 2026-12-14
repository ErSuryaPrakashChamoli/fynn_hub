<?php

namespace App\Services\Meta;

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\LeadChannel;
use App\Models\LeadSource;
use App\Models\MetaLeadForm;
use App\Models\MetaPage;
use App\Models\SourceFieldMapping;
use App\Services\Consent\ConsentStatement;
use App\Services\Intake\IncomingLead;
use App\Support\AmountParser;
use App\Support\PhoneNumber;
use App\Support\Timestamp;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Turns a Meta lead (Graph API `field_data` plus ad attribution) into a
 * FynnHub lead. Meta's standard questions are mapped automatically; custom
 * questions use the form's field mappings, then the source's, then a few
 * well-known keys. A lead with `platform` "ig" is an Instagram lead.
 */
class MetaLeadMapper
{
    /**
     * @var array<string, string>
     */
    private const array DefaultMappings = [
        'full_name' => 'name',
        'first_name' => 'first_name',
        'last_name' => 'last_name',
        'phone_number' => 'mobile',
        'phone' => 'mobile',
        'mobile_number' => 'mobile',
        'email' => 'email',
        'work_email' => 'email',
        'city' => 'city',
        'state' => 'state',
        'province' => 'state',
        'zip_code' => 'pincode',
        'post_code' => 'pincode',
        'postal_code' => 'pincode',
        'company_name' => 'company_name',
        'loan_type' => 'product',
        'loan_product' => 'product',
        'which_loan_do_you_need' => 'product',
        'product' => 'product',
        'loan_amount' => 'amount',
        'required_loan_amount' => 'amount',
        'monthly_income' => 'monthly_income',
        'monthly_salary' => 'monthly_income',
        'net_monthly_salary' => 'monthly_income',
        'salary' => 'monthly_income',
        'employment_type' => 'employment_type',
        'occupation' => 'employment_type',
        'business_name' => 'business_name',
    ];

    /**
     * @param  array<string, mixed>  $lead  a Graph API lead object
     */
    public function toIncomingLead(array $lead, MetaPage $page, ?MetaLeadForm $form): IncomingLead
    {
        $isInstagram = ($lead['platform'] ?? null) === 'ig';
        $source = LeadSource::findByCode($isInstagram ? LeadSource::Instagram : LeadSource::Facebook)
            ?? throw new RuntimeException('The Facebook / Instagram lead sources are missing. Run the LeadSourceSeeder.');

        $answers = $this->answers((array) ($lead['field_data'] ?? []));
        $mapped = $this->map($answers, $source, $form);

        $name = $mapped['name'] ?? trim(($mapped['first_name'] ?? '').' '.($mapped['last_name'] ?? ''));
        $rawMobile = $mapped['mobile'] ?? null;
        $email = isset($mapped['email']) ? Str::lower(trim($mapped['email'])) : null;
        $leadgenId = (string) ($lead['id'] ?? '');

        return new IncomingLead(
            source: $source,
            workspaceId: $page->workspace_id,
            name: $name === '' ? null : Str::limit($name, 150, ''),
            mobile: PhoneNumber::normalise($rawMobile),
            rawMobile: $rawMobile,
            email: filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email,
            product: $mapped['product'] ?? $form?->product?->code,
            productName: $mapped['product'] ?? null,
            amount: AmountParser::parse($mapped['amount'] ?? null),
            city: $mapped['city'] ?? null,
            state: $mapped['state'] ?? null,
            pincode: isset($mapped['pincode']) && preg_match('/^\d{6}$/', $mapped['pincode']) === 1 ? $mapped['pincode'] : null,
            employmentType: isset($mapped['employment_type']) ? Str::limit($mapped['employment_type'], 40, '') : null,
            monthlyIncome: AmountParser::parse($mapped['monthly_income'] ?? null),
            companyName: $mapped['company_name'] ?? null,
            businessName: $mapped['business_name'] ?? null,
            externalId: $leadgenId,
            event: 'lead.created',
            formType: isset($lead['form_id']) ? (string) $lead['form_id'] : $form?->form_id,
            formName: $form?->name,
            submittedAt: Timestamp::parse($lead['created_time'] ?? null),
            channel: $isInstagram ? LeadChannel::Instagram : LeadChannel::Facebook,
            metaLeadId: $leadgenId,
            attribution: [
                'platform' => $isInstagram ? 'instagram' : 'facebook',
                'campaign_id' => $lead['campaign_id'] ?? null,
                'campaign_name' => $lead['campaign_name'] ?? null,
                'adset_id' => $lead['adset_id'] ?? null,
                'adset_name' => $lead['adset_name'] ?? null,
                'ad_id' => $lead['ad_id'] ?? null,
                'ad_name' => $lead['ad_name'] ?? null,
                'form_id' => $lead['form_id'] ?? $form?->form_id,
                'form_name' => $form?->name,
                'is_organic' => isset($lead['is_organic']) ? (bool) $lead['is_organic'] : null,
            ],
            extra: array_filter([
                'meta_page_id' => $page->page_id,
                'meta_page_name' => $page->name,
            ]),
            snapshot: [
                'leadgen_id' => $leadgenId,
                'page_id' => $page->page_id,
                'form_id' => $lead['form_id'] ?? null,
                'created_time' => $lead['created_time'] ?? null,
                'platform' => $lead['platform'] ?? null,
                'answers' => $answers,
                'custom_disclaimer_responses' => $lead['custom_disclaimer_responses'] ?? null,
            ],
            consents: $this->consents((array) ($lead['custom_disclaimer_responses'] ?? []), $lead['created_time'] ?? null),
        );
    }

    /**
     * Each custom disclaimer checkbox on the lead form becomes a consent to
     * be contacted, granted when ticked and refused when not. The checkbox
     * key is kept as evidence; Meta does not return the wording.
     *
     * @param  array<int, mixed>  $responses
     * @return list<ConsentStatement>
     */
    private function consents(array $responses, mixed $createdTime): array
    {
        $statements = [];

        foreach ($responses as $response) {
            if (! is_array($response) || ! isset($response['checkbox_key'])) {
                continue;
            }

            $statements[] = new ConsentStatement(
                purpose: ConsentPurpose::LeadContact,
                status: filter_var($response['is_checked'] ?? false, FILTER_VALIDATE_BOOLEAN) ? ConsentStatus::Granted : ConsentStatus::Denied,
                source: ConsentSource::MetaLeadForm,
                capturedAt: Timestamp::parse($createdTime),
                evidence: ['checkbox_key' => Str::limit((string) $response['checkbox_key'], 191, '')],
            );
        }

        return $statements;
    }

    /**
     * @param  array<int, mixed>  $fieldData
     * @return array<string, string>
     */
    private function answers(array $fieldData): array
    {
        $answers = [];

        foreach ($fieldData as $field) {
            if (! is_array($field) || ! isset($field['name'])) {
                continue;
            }

            $values = array_filter((array) ($field['values'] ?? []), 'is_scalar');
            $answers[(string) $field['name']] = trim(implode(', ', $values));
        }

        return $answers;
    }

    /**
     * @param  array<string, string>  $answers
     * @return array<string, string>
     */
    private function map(array $answers, LeadSource $source, ?MetaLeadForm $form): array
    {
        $configured = SourceFieldMapping::query()
            ->where('lead_source_id', $source->getKey())
            ->where(fn ($query) => $query->whereNull('meta_lead_form_id')->when($form !== null, fn ($query) => $query->orWhere('meta_lead_form_id', $form->getKey())))
            ->orderByRaw('meta_lead_form_id is null')
            ->get()
            ->unique('external_field')
            ->pluck('target_field', 'external_field');

        $mapped = [];

        foreach ($answers as $key => $value) {
            $target = $configured[$key] ?? self::DefaultMappings[Str::snake(Str::lower($key))] ?? null;

            if ($target === null || $target === 'ignore' || $value === '' || isset($mapped[$target])) {
                continue;
            }

            $mapped[$target] = Str::limit($value, 250, '');
        }

        return $mapped;
    }
}
