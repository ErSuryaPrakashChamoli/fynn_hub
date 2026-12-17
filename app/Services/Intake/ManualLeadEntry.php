<?php

namespace App\Services\Intake;

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\LeadChannel;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditLogger;
use App\Services\Consent\ConsentStatement;
use App\Support\PhoneNumber;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A lead a team member takes down by hand: a phone call, a walk-in, a
 * referral, an event, an email or a WhatsApp chat. It goes through the
 * same intake pipeline as every other source, so duplicates, consent,
 * scoring, review and distribution all apply. Validated like the partner
 * API: a name and a valid mobile or email are required.
 */
class ManualLeadEntry
{
    public const string ConsentGranted = 'granted';

    public const string ConsentDenied = 'denied';

    public const string ConsentNotAsked = 'not_asked';

    public function __construct(
        private LeadIntake $intake,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function record(array $data, User $user): IntakeResult
    {
        $data = array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $data);
        $restricted = TenantContext::workspaceIds() !== null;

        $validator = Validator::make($data, [
            'lead_source_id' => ['required', 'integer'],
            'channel' => ['required', Rule::in(array_map(fn (LeadChannel $channel): string => $channel->value, LeadChannel::manualEntry()))],
            'workspace_id' => [$restricted ? 'required' : 'nullable', 'integer'],
            'name' => ['required', 'string', 'max:150'],
            'mobile' => ['nullable', 'string', 'max:30', 'required_without:email'],
            'email' => ['nullable', 'email', 'max:191', 'required_without:mobile'],
            'product' => ['nullable', 'string', 'max:150'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'pincode' => ['nullable', 'regex:/^\d{6}$/'],
            'employment_type' => ['nullable', 'string', 'max:40'],
            'monthly_income' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'company_name' => ['nullable', 'string', 'max:191'],
            'campaign' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'consent' => ['required', Rule::in([self::ConsentGranted, self::ConsentDenied, self::ConsentNotAsked])],
            'consent_wording' => ['nullable', 'string', 'max:2000'],
            'marketing_consent' => ['nullable', Rule::in([self::ConsentGranted, self::ConsentDenied, self::ConsentNotAsked])],
            'marketing_consent_wording' => ['nullable', 'string', 'max:2000'],
            'ad_measurement_consent' => ['nullable', Rule::in([self::ConsentGranted, self::ConsentDenied, self::ConsentNotAsked])],
            'ad_measurement_consent_wording' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'lead_source_id' => 'lead source',
            'workspace_id' => 'workspace',
        ]);

        $validator->after(function ($validator) use ($data): void {
            if (filled($data['mobile'] ?? null) && PhoneNumber::normalise((string) $data['mobile']) === null) {
                $validator->errors()->add('mobile', 'The mobile must be a valid 10-digit Indian mobile number.');
            }

            if (is_numeric($data['lead_source_id'] ?? null) && $this->source((int) $data['lead_source_id']) === null) {
                $validator->errors()->add('lead_source_id', 'Choose an active lead source.');
            }

            if (is_numeric($data['workspace_id'] ?? null) && ! $this->workspaceAllowed((int) $data['workspace_id'])) {
                $validator->errors()->add('workspace_id', 'Choose one of your active workspaces.');
            }
        });

        $valid = $validator->validate();

        $source = $this->source((int) $valid['lead_source_id']);
        $channel = LeadChannel::from((string) $valid['channel']);
        $email = filled($valid['email'] ?? null) ? Str::lower((string) $valid['email']) : null;

        $incoming = new IncomingLead(
            source: $source,
            workspaceId: filled($valid['workspace_id'] ?? null) ? (int) $valid['workspace_id'] : null,
            name: (string) $valid['name'],
            mobile: PhoneNumber::normalise($valid['mobile'] ?? null),
            rawMobile: filled($valid['mobile'] ?? null) ? (string) $valid['mobile'] : null,
            email: $email,
            product: $this->filled($valid, 'product'),
            amount: is_numeric($valid['amount'] ?? null) ? (float) $valid['amount'] : null,
            city: $this->filled($valid, 'city'),
            state: $this->filled($valid, 'state'),
            pincode: $this->filled($valid, 'pincode'),
            employmentType: $this->filled($valid, 'employment_type'),
            monthlyIncome: is_numeric($valid['monthly_income'] ?? null) ? (float) $valid['monthly_income'] : null,
            companyName: $this->filled($valid, 'company_name'),
            externalId: 'manual:'.Str::uuid7()->toString(),
            message: $this->filled($valid, 'notes'),
            channel: $channel,
            attribution: ['campaign_name' => $this->filled($valid, 'campaign')],
            extra: ['entered_by_user_id' => $user->getKey()],
            snapshot: [
                ...Arr::except(array_filter($valid, fn (mixed $value): bool => $value !== null && $value !== ''), ['consent_wording', 'marketing_consent_wording', 'ad_measurement_consent_wording']),
                'entered_by_user_id' => $user->getKey(),
            ],
            consents: $this->consents($valid, $user),
        );

        $result = $this->intake->ingest($incoming);

        $this->audit->log(
            'lead.entered',
            ($result->created ? 'Entered lead ' : 'Entered a repeat enquiry on lead ').$result->lead->reference.' by hand ('.$channel->getLabel().')',
            $result->lead,
            ['channel' => $channel->value, 'source' => $source->code, 'created' => $result->created],
            $user,
        );

        return $result;
    }

    /**
     * What the customer said about being contacted, and separately about
     * marketing messages and about sharing with ad platforms, as the team
     * member recorded it. "Not asked" records nothing.
     *
     * @param  array<string, mixed>  $valid
     * @return list<ConsentStatement>
     */
    private function consents(array $valid, User $user): array
    {
        $answers = [
            [ConsentPurpose::LeadContact, $valid['consent'], $this->filled($valid, 'consent_wording')],
            [ConsentPurpose::Marketing, $valid['marketing_consent'] ?? self::ConsentNotAsked, $this->filled($valid, 'marketing_consent_wording')],
            [ConsentPurpose::AdMeasurement, $valid['ad_measurement_consent'] ?? self::ConsentNotAsked, $this->filled($valid, 'ad_measurement_consent_wording')],
        ];

        return array_values(array_map(
            fn (array $answer): ConsentStatement => new ConsentStatement(
                purpose: $answer[0],
                status: $answer[1] === self::ConsentGranted ? ConsentStatus::Granted : ConsentStatus::Denied,
                source: ConsentSource::Operator,
                wording: $answer[2],
                evidence: ['entry' => 'manual', 'channel' => (string) $valid['channel']],
                recordedByUserId: $user->getKey(),
            ),
            array_filter($answers, fn (array $answer): bool => $answer[1] !== self::ConsentNotAsked),
        ));
    }

    private function source(int $id): ?LeadSource
    {
        return LeadSource::query()->whereKey($id)->where('is_active', true)->first();
    }

    private function workspaceAllowed(int $id): bool
    {
        $visible = TenantContext::workspaceIds();

        return ($visible === null || in_array($id, array_map(intval(...), $visible), true))
            && Workspace::query()->whereKey($id)->where('status', 'active')->exists();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function filled(array $values, string $key): ?string
    {
        return filled($values[$key] ?? null) ? (string) $values[$key] : null;
    }
}
