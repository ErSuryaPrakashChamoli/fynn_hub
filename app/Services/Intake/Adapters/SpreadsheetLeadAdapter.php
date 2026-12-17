<?php

namespace App\Services\Intake\Adapters;

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Models\LeadImport;
use App\Services\Consent\ConsentStatement;
use App\Services\Imports\ImportFields;
use App\Services\Intake\IncomingLead;
use App\Support\AmountParser;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads one spreadsheet row (already mapped to FynnHub fields). Imports are
 * validated strictly, like the partner API: a row needs a name and a valid
 * mobile or email, so the person uploading can fix the file instead of
 * filling the review queue.
 */
class SpreadsheetLeadAdapter
{
    /**
     * Dates people type in Indian spreadsheets, day first. A two-digit
     * year is tried before a four-digit one, so "05/12/26" is 2026.
     *
     * @var list<string>
     */
    private const array DateFormats = [
        'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d',
        'd/m/y H:i', 'd/m/y', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y',
        'd-m-y', 'd-m-Y H:i:s', 'd-m-Y H:i', 'd-m-Y', 'd.m.Y', 'd M Y', 'd-M-Y', 'd M Y H:i',
    ];

    private const array Yes = ['yes', 'y', 'true', '1', 'agreed', 'agree', 'granted', 'opted in', 'opt in'];

    private const array No = ['no', 'n', 'false', '0', 'declined', 'refused', 'denied', 'opted out', 'opt out'];

    /**
     * @param  array<string, string>  $values  field => cell text
     *
     * @throws ValidationException
     */
    public function toIncomingLead(array $values, LeadImport $import, int $rowNumber): IncomingLead
    {
        $values = array_map(fn (string $value): string => trim($value), $values);
        $name = $this->name($values);
        $timezone = new DateTimeZone($import->organization?->timezone ?? (string) config('app.timezone'));

        $validator = Validator::make([...$values, 'name' => $name], [
            'name' => ['required', 'string', 'max:150'],
            'mobile' => ['nullable', 'string', 'max:30', 'required_without:email'],
            'email' => ['nullable', 'email', 'max:191', 'required_without:mobile'],
            'pincode' => ['nullable', 'regex:/^\d{6}$/'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'employment_type' => ['nullable', 'string', 'max:40'],
            'company_name' => ['nullable', 'string', 'max:191'],
            'business_name' => ['nullable', 'string', 'max:191'],
            'external_id' => ['nullable', 'string', 'max:150'],
            'product' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'utm_source' => ['nullable', 'string', 'max:255'],
            'utm_medium' => ['nullable', 'string', 'max:255'],
            'utm_campaign' => ['nullable', 'string', 'max:255'],
        ], [], collect(ImportFields::Fields)->map(fn (array $field): string => $field[0])->all());

        $validator->after(function ($validator) use ($values, $timezone): void {
            if (filled($values['mobile'] ?? null) && PhoneNumber::normalise($values['mobile']) === null) {
                $validator->errors()->add('mobile', 'Mobile must be a valid 10-digit Indian mobile number.');
            }

            foreach (['amount' => 'Loan amount', 'monthly_income' => 'Monthly income'] as $field => $label) {
                if (filled($values[$field] ?? null) && AmountParser::parse($values[$field]) === null) {
                    $validator->errors()->add($field, "{$label} must be a number, such as 500000 or 5 lakh.");
                }
            }

            if (filled($values['submitted_at'] ?? null)) {
                $date = $this->date($values['submitted_at'], $timezone);

                if ($date === null) {
                    $validator->errors()->add('submitted_at', 'Enquiry date must be a date, such as 25/12/2026.');
                } elseif ($date->isFuture()) {
                    $validator->errors()->add('submitted_at', 'Enquiry date cannot be in the future.');
                }
            }

            if (filled($values['consent'] ?? null) && $this->consentAnswer($values['consent']) === null) {
                $validator->errors()->add('consent', 'Consent must be yes or no.');
            }

            if (filled($values['marketing_consent'] ?? null) && $this->consentAnswer($values['marketing_consent']) === null) {
                $validator->errors()->add('marketing_consent', 'Consent to marketing must be yes or no.');
            }

            if (filled($values['ad_measurement_consent'] ?? null) && $this->consentAnswer($values['ad_measurement_consent']) === null) {
                $validator->errors()->add('ad_measurement_consent', 'Consent to sharing with ad platforms must be yes or no.');
            }
        });

        $validator->validate();

        $submittedAt = filled($values['submitted_at'] ?? null) ? $this->date($values['submitted_at'], $timezone) : null;
        $email = filled($values['email'] ?? null) ? Str::lower($values['email']) : null;

        return new IncomingLead(
            source: $import->source,
            workspaceId: $import->workspace_id,
            name: $name,
            mobile: PhoneNumber::normalise($values['mobile'] ?? null),
            rawMobile: $values['mobile'] ?? null,
            email: $email,
            product: $this->filled($values, 'product'),
            amount: filled($values['amount'] ?? null) ? AmountParser::parse($values['amount']) : null,
            city: $this->filled($values, 'city'),
            state: $this->filled($values, 'state'),
            pincode: $this->filled($values, 'pincode'),
            employmentType: $this->filled($values, 'employment_type'),
            monthlyIncome: filled($values['monthly_income'] ?? null) ? AmountParser::parse($values['monthly_income']) : null,
            companyName: $this->filled($values, 'company_name'),
            businessName: $this->filled($values, 'business_name'),
            externalId: $this->filled($values, 'external_id') ?? 'import:'.substr($import->file_hash, 0, 24).':'.$rowNumber,
            formName: Str::limit($import->file_name, 250, ''),
            submittedAt: $submittedAt,
            message: $this->filled($values, 'notes'),
            attribution: [
                'utm_source' => $this->filled($values, 'utm_source'),
                'utm_medium' => $this->filled($values, 'utm_medium'),
                'utm_campaign' => $this->filled($values, 'utm_campaign'),
                'gclid' => $this->filled($values, 'gclid'),
            ],
            extra: ['import_id' => $import->getKey(), 'import_row' => $rowNumber],
            snapshot: array_filter($values, fn (string $value): bool => $value !== ''),
            consents: $this->consents($values, $import, $rowNumber, $submittedAt),
        );
    }

    /**
     * @param  array<string, string>  $values
     */
    private function name(array $values): ?string
    {
        $name = $this->filled($values, 'name') ?? trim(($values['first_name'] ?? '').' '.($values['last_name'] ?? ''));

        return $name === '' ? null : $name;
    }

    /**
     * A consent column answers per row; otherwise the uploader's declaration
     * covers every row. Marketing consent and consent to sharing with ad
     * platforms come only from their own columns: the declaration is about
     * contact for the enquiry.
     *
     * @param  array<string, string>  $values
     * @return list<ConsentStatement>
     */
    private function consents(array $values, LeadImport $import, int $rowNumber, ?CarbonImmutable $submittedAt): array
    {
        $answer = filled($values['consent'] ?? null) ? $this->consentAnswer($values['consent']) : null;
        $columns = [
            ConsentPurpose::Marketing->value => filled($values['marketing_consent'] ?? null) ? $this->consentAnswer($values['marketing_consent']) : null,
            ConsentPurpose::AdMeasurement->value => filled($values['ad_measurement_consent'] ?? null) ? $this->consentAnswer($values['ad_measurement_consent']) : null,
        ];

        return array_values(array_filter([
            $answer !== null || $import->consent_declared ? $this->contactConsent($answer, $import, $rowNumber, $submittedAt) : null,
            ...array_map(
                fn (string $purpose, ?bool $given): ?ConsentStatement => $given === null ? null : new ConsentStatement(
                    purpose: ConsentPurpose::from($purpose),
                    status: $given ? ConsentStatus::Granted : ConsentStatus::Denied,
                    source: ConsentSource::Import,
                    capturedAt: $submittedAt,
                    evidence: ['import_id' => $import->getKey(), 'row' => $rowNumber],
                ),
                array_keys($columns),
                $columns,
            ),
        ]));
    }

    private function contactConsent(?bool $answer, LeadImport $import, int $rowNumber, ?CarbonImmutable $submittedAt): ConsentStatement
    {
        return new ConsentStatement(
            purpose: ConsentPurpose::LeadContact,
            status: $answer === false ? ConsentStatus::Denied : ConsentStatus::Granted,
            source: ConsentSource::Import,
            wording: $import->consent_wording,
            capturedAt: $submittedAt,
            evidence: array_filter([
                'import_id' => $import->getKey(),
                'row' => $rowNumber,
                'declared_by_uploader' => $answer === null ? true : null,
            ]),
        );
    }

    private function consentAnswer(string $value): ?bool
    {
        $value = Str::lower(trim($value));

        return match (true) {
            in_array($value, self::Yes, true) => true,
            in_array($value, self::No, true) => false,
            default => null,
        };
    }

    /**
     * A date typed without a timezone is in the organization's timezone.
     */
    private function date(string $value, DateTimeZone $timezone): ?CarbonImmutable
    {
        foreach (self::DateFormats as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value, $timezone);
            $problems = DateTimeImmutable::getLastErrors();

            if ($date !== false && ($problems === false || $problems['warning_count'] + $problems['error_count'] === 0) && (int) $date->format('Y') >= 2000) {
                return CarbonImmutable::instance($date);
            }
        }

        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}T/', $value) === 1 ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, string>  $values
     */
    private function filled(array $values, string $field): ?string
    {
        $value = $values[$field] ?? '';

        return $value === '' ? null : $value;
    }
}
