<?php

namespace App\Services\Imports;

use Illuminate\Support\Str;

/**
 * The FynnHub fields a spreadsheet column can be mapped to, with the header
 * names recognised automatically.
 */
final class ImportFields
{
    /**
     * Field => [label, recognised headers].
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const array Fields = [
        'name' => ['Full name', ['name', 'full name', 'customer name', 'fullname', 'client name', 'applicant name', 'lead name', 'customer']],
        'first_name' => ['First name', ['first name', 'firstname', 'given name']],
        'last_name' => ['Last name', ['last name', 'lastname', 'surname']],
        'mobile' => ['Mobile', ['mobile', 'mobile number', 'mobile no', 'phone', 'phone number', 'phone no', 'contact number', 'contact no', 'cell', 'whatsapp number']],
        'email' => ['Email', ['email', 'email address', 'e mail', 'mail', 'email id']],
        'product' => ['Loan product', ['product', 'loan type', 'loan product', 'product name']],
        'amount' => ['Loan amount', ['amount', 'loan amount', 'required amount', 'requested amount', 'required loan amount']],
        'city' => ['City', ['city', 'town']],
        'state' => ['State', ['state']],
        'pincode' => ['Pincode', ['pincode', 'pin code', 'pin', 'zip', 'zip code', 'postal code']],
        'employment_type' => ['Employment type', ['employment', 'employment type', 'occupation', 'profession']],
        'monthly_income' => ['Monthly income', ['income', 'monthly income', 'salary', 'monthly salary', 'net salary', 'net monthly salary']],
        'company_name' => ['Company', ['company', 'company name', 'employer']],
        'business_name' => ['Business name', ['business', 'business name', 'firm name']],
        'external_id' => ['Your lead ID', ['id', 'lead id', 'external id', 'reference', 'ref', 'reference number']],
        'submitted_at' => ['Enquiry date', ['date', 'created at', 'submitted at', 'enquiry date', 'lead date', 'created', 'created time']],
        'utm_source' => ['UTM source', ['utm source']],
        'utm_medium' => ['UTM medium', ['utm medium']],
        'utm_campaign' => ['Campaign', ['utm campaign', 'campaign', 'campaign name']],
        'gclid' => ['Google click ID (GCLID)', ['gclid', 'google click id']],
        'consent' => ['Consent to contact (yes / no)', ['consent', 'opt in', 'optin', 'agreed', 'consent given', 'consent to contact']],
        'marketing_consent' => ['Consent to marketing (yes / no)', ['marketing consent', 'consent to marketing', 'marketing opt in', 'marketing optin', 'promotional consent']],
        'ad_measurement_consent' => ['Consent to sharing with ad platforms (yes / no)', ['ad consent', 'ads consent', 'ad measurement consent', 'consent to ads', 'advertising consent']],
        'notes' => ['Notes', ['notes', 'note', 'remarks', 'comment', 'comments', 'message']],
    ];

    public static function label(string $field): string
    {
        return self::Fields[$field][0] ?? $field;
    }

    /**
     * Map each field to the first header that matches one of its names.
     * A header is used for one field at most.
     *
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    public static function guess(array $headers): array
    {
        $normalised = [];

        foreach ($headers as $header) {
            $normalised[$header] = self::normalise($header);
        }

        $map = [];

        foreach (self::Fields as $field => [, $names]) {
            foreach ($normalised as $header => $key) {
                if (in_array($key, $names, true) && ! in_array($header, $map, true)) {
                    $map[$field] = $header;

                    break;
                }
            }
        }

        return $map;
    }

    private static function normalise(string $header): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower($header)));
    }
}
