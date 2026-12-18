<?php

use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\IntegrationProvider;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\PoolEntryStatus;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadSubmission;
use App\Models\LmsEmployee;
use App\Models\LmsStatusMapping;
use App\Models\LoanProduct;
use App\Services\Distribution\DistributionEngine;
use App\Services\Distribution\LeadDistributor;
use App\Services\Lms\LmsPayloadBuilder;
use App\Services\Lms\TenantLmsClient;
use App\Services\Outbound\RemoteResponse;
use Database\Seeders\LmsStatusMappingSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Yaml\Yaml;

uses(LazilyRefreshDatabase::class);

/**
 * What FLI and its simulated LMS exchange, against the LMS API documented
 * in docs/api/openapi.yaml. The LMS itself does not offer this API yet, so
 * this proves FLI's side of the contract only.
 */
beforeEach(fn () => Http::preventStrayRequests());

/**
 * @return array<string, mixed>
 */
function lmsContract(): array
{
    static $contract = null;

    return $contract ??= Yaml::parseFile(base_path('docs/api/openapi.yaml'));
}

/**
 * Where a value departs from a schema of the contract. Fields the schema
 * does not name count too when $isStrict (what FLI sends).
 *
 * @param  array<string, mixed>  $schema
 * @return list<string>
 */
function contractProblems(mixed $value, array $schema, bool $isStrict, string $at = 'body'): array
{
    if (isset($schema['$ref'])) {
        return contractProblems($value, data_get(lmsContract(), str_replace('/', '.', substr($schema['$ref'], 2))), $isStrict, $at);
    }

    $types = (array) ($schema['type'] ?? []);
    $type = match (true) {
        $value === null => 'null',
        is_bool($value) => 'boolean',
        is_int($value) => 'integer',
        is_float($value) => 'number',
        is_string($value) => 'string',
        // An empty PHP array is both an empty list and an empty object.
        $value === [] => in_array('object', $types, true) ? 'object' : 'array',
        default => array_is_list($value) ? 'array' : 'object',
    };

    if ($types !== [] && ! in_array($type, $types, true) && ! ($type === 'integer' && in_array('number', $types, true))) {
        return ["{$at} is {$type}, not ".implode(' or ', $types)];
    }

    $problems = [];

    if (isset($schema['const']) && $value !== $schema['const']) {
        $problems[] = "{$at} is not ".json_encode($schema['const']);
    }

    if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
        $problems[] = "{$at} is not one of ".implode(', ', $schema['enum']);
    }

    if (is_string($value)) {
        $isShort = isset($schema['minLength']) && mb_strlen($value) < $schema['minLength'];
        $isLong = isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength'];
        $isMisshapen = isset($schema['pattern']) && preg_match('/'.$schema['pattern'].'/', $value) !== 1;
        $isNoDate = isset($schema['format']) && preg_match($schema['format'] === 'date' ? '/^\d{4}-\d\d-\d\d$/' : '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(Z|[+-]\d\d:\d\d)$/', $value) !== 1;

        if ($isShort || $isLong || $isMisshapen || $isNoDate) {
            $problems[] = "{$at} has the wrong form";
        }
    }

    if ($type === 'array') {
        foreach ($value as $index => $item) {
            $problems = [...$problems, ...contractProblems($item, $schema['items'] ?? [], $isStrict, "{$at}.{$index}")];
        }
    }

    if ($type === 'object' && isset($schema['properties'])) {
        foreach (array_diff($schema['required'] ?? [], array_keys($value)) as $missing) {
            $problems[] = "{$at}.{$missing} is missing";
        }

        foreach ($value as $name => $item) {
            if (isset($schema['properties'][$name])) {
                $problems = [...$problems, ...contractProblems($item, $schema['properties'][$name], $isStrict, "{$at}.{$name}")];
            } elseif ($isStrict && ! ($schema['additionalProperties'] ?? false)) {
                $problems[] = "{$at}.{$name} is not documented";
            }
        }
    }

    return $problems;
}

/**
 * Where a request FLI sent departs from the contract: its path and method,
 * query, headers and body.
 *
 * @return list<string>
 */
function requestProblems(Request $request): array
{
    $path = parse_url($request->url(), PHP_URL_PATH);
    $documented = Arr::first(array_keys(lmsContract()['paths']), fn (string $template): bool => preg_match('#^'.preg_replace('/\{\w+\}/', '[^/]+', $template).'$#', $path) === 1);
    $operation = lmsContract()['paths'][$documented][strtolower($request->method())] ?? null;

    if ($operation === null) {
        return ["{$request->method()} {$path} is not documented"];
    }

    $parameters = collect($operation['parameters'])->map(fn (array $parameter): array => isset($parameter['$ref']) ? data_get(lmsContract(), str_replace('/', '.', substr($parameter['$ref'], 2))) : $parameter)->groupBy('in');
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
    $problems = array_map(fn (string $name): string => "the query's {$name} is not documented", array_diff(array_keys($query), $parameters->get('query', collect())->pluck('name')->all()));

    foreach ($parameters['header'] as $header) {
        $problems = [...$problems, ...contractProblems($request->header($header['name'])[0] ?? null, $header['schema'], true, $header['name'])];
    }

    if (isset($operation['requestBody'])) {
        $problems = [...$problems, ...contractProblems($request->data(), $operation['requestBody']['content']['application/json']['schema'], true)];
    }

    return array_map(fn (string $problem): string => "{$operation['operationId']}: {$problem}", array_values($problems));
}

/**
 * A lead with everything FLI knows about one filled in.
 */
function completeLead(): Lead
{
    $lead = Lead::factory()
        ->for(Contact::factory()->withMobile('9876543210'))
        ->for(LoanProduct::factory()->create(['lms_code' => 'personal_loan']), 'product')
        ->create([
            'state' => 'Maharashtra', 'pincode' => '411001', 'monthly_income' => 85000, 'company_name' => 'Acme', 'business_name' => 'Acme Stores',
            'employment_type' => 'salaried', 'product_name' => 'Personal Loan', 'external_source_id' => 'ext-1', 'source_created_at' => now()->subMinute(), 'extra' => ['mobile_verified' => true],
        ]);
    $submission = LeadSubmission::factory()->for($lead)->create(['form_type' => 'apply', 'form_name' => 'Apply now', 'payload' => ['message' => 'Call after six']]);
    $submission->attribution()->create(['lead_id' => $lead->id, 'utm_source' => 'google', 'campaign_name' => 'Diwali']);

    return $lead;
}

it('calls the LMS only as the contract documents', function () {
    connectLms()->update(['settings' => ['assignment_api' => true]]);
    Http::fake(['*' => Http::response([])]);
    $lead = completeLead();
    $lms = app(TenantLmsClient::class);
    $payloads = app(LmsPayloadBuilder::class);

    $lms->createLead($payloads->build($lead), app(LeadDistributor::class)->idempotencyKey($lead));

    foreach ([DecisionOutcome::Requested, DecisionOutcome::Pooled] as $outcome) {
        $decision = $lead->distributionDecisions()->create(['strategy' => DistributionStrategy::Fcfs, 'outcome' => $outcome, 'requested_lms_employee_id' => 'E-104', 'decided_at' => now()]);
        $lead->poolEntries()->create(['distribution_decision_id' => $decision->id, 'pool' => 'open', 'status' => PoolEntryStatus::Open, 'opened_at' => now(), 'expires_at' => now()->addHour()]);
        $lms->createLead($payloads->build($lead->fresh()), 'fynnhub:key');
    }

    $lms->showLead($lead->central_lead_id);
    $lms->listLeads(now()->subDay(), 'next-page');
    $lms->leadEvents($lead->central_lead_id, 4);
    $lms->health();
    $lms->assignmentCandidates($lead->central_lead_id, ['product' => 'personal_loan', 'pincode' => '411001', 'city' => 'Pune', 'workspace' => 'acme']);

    $problems = Http::recorded()->flatMap(fn (array $pair): array => requestProblems($pair[0]));

    expect($problems->all())->toBe([])
        ->and(Http::recorded())->toHaveCount(8)
        ->and(Http::recorded()->take(3)->map(fn (array $pair): string => $pair[0]['assignment']['mode'])->all())->toBe(['lms', 'requested', 'pool']);
});

it('asks for an assignment only as the contract documents', function (?string $employeeId, string $mode) {
    connectLms();
    Http::fake(['*' => Http::response(['assigned' => true, 'assignee' => ['lms_employee_id' => 'E-104', 'name' => 'Priya']])]);
    $lead = Lead::factory()->delivered()->create();
    $decision = $lead->distributionDecisions()->create(['strategy' => DistributionStrategy::Manual, 'outcome' => DecisionOutcome::Requested, 'requested_lms_employee_id' => $employeeId, 'decided_at' => now()]);

    app(DistributionEngine::class)->requestAssignment($decision);

    $sent = Http::recorded()->sole()[0];

    expect(requestProblems($sent))->toBe([])
        ->and($sent['mode'])->toBe($mode)
        ->and(parse_url($sent->url(), PHP_URL_PATH))->toBe("/api/fynnhub/v1/leads/{$lead->central_lead_id}/assignment");
})->with(['an employee' => ['E-104', 'requested'], 'whoever the LMS chooses' => [null, 'auto']]);

it('takes a 2xx without what the contract requires for a fault to retry, not for an answer', function (string $field, Closure $call) {
    connectLms();
    $lms = app(TenantLmsClient::class);
    $lead = Lead::factory()->delivered()->create();
    Http::fakeSequence()->push('<!doctype html><title>Sign in</title>')->push(['message' => 'ok'])->push([$field => []]);

    foreach (range(1, 2) as $_) {
        $response = $call($lms, $lead->central_lead_id);

        expect($response->status)->toBe(200)
            ->and($response->successful())->toBeFalse()
            ->and($response->isRetryable())->toBeTrue()
            ->and($response->error)->toContain("without \"{$field}\"");
    }

    expect($call($lms, $lead->central_lead_id)->successful())->toBeTrue();
})->with([
    'show' => ['state', fn (TenantLmsClient $lms, string $id) => $lms->showLead($id)],
    'list' => ['data', fn (TenantLmsClient $lms) => $lms->listLeads()],
    'events' => ['data', fn (TenantLmsClient $lms, string $id) => $lms->leadEvents($id)],
    'health' => ['status', fn (TenantLmsClient $lms) => $lms->health()],
    'candidates' => ['candidates', fn (TenantLmsClient $lms, string $id) => $lms->assignmentCandidates($id)],
    'assignment' => ['assigned', fn (TenantLmsClient $lms, string $id) => $lms->requestAssignment($id, ['mode' => 'auto'], 'key-1')],
]);

it('simulates an LMS that answers as the contract documents', function (string $path, string $method, int $status, Closure $call) {
    connectLms(IntegrationProvider::Simulated);
    LmsEmployee::query()->create(['lms_employee_id' => 'E-104', 'name' => 'Priya']);
    $lead = completeLead();

    /** @var RemoteResponse $response */
    $response = $call(app(TenantLmsClient::class), $lead);
    $documented = lmsContract()['paths'][$path][$method]['responses'][(string) $status];

    expect($response->status)->toBe($status)
        ->and(contractProblems($response->json, $documented['content']['application/json']['schema'] ?? [], false))->toBe([]);
})->with([
    'accepts a lead' => ['/api/fynnhub/v1/leads', 'post', 201, fn (TenantLmsClient $lms, Lead $lead) => $lms->createLead(app(LmsPayloadBuilder::class)->build($lead), 'key-1')],
    'accepts and assigns a lead' => ['/api/fynnhub/v1/leads', 'post', 201, fn (TenantLmsClient $lms, Lead $lead) => $lms->createLead([...app(LmsPayloadBuilder::class)->build($lead), 'assignment' => ['mode' => 'requested', 'requested_lms_employee_id' => 'E-104']], 'key-1')],
    'accepts a lead and refuses its employee' => ['/api/fynnhub/v1/leads', 'post', 201, fn (TenantLmsClient $lms, Lead $lead) => $lms->createLead([...app(LmsPayloadBuilder::class)->build($lead), 'assignment' => ['mode' => 'requested', 'requested_lms_employee_id' => 'E-9']], 'key-1')],
    'repeats its answer' => ['/api/fynnhub/v1/leads', 'post', 200, function (TenantLmsClient $lms, Lead $lead) {
        $lms->createLead(app(LmsPayloadBuilder::class)->build($lead), 'key-1');

        return $lms->createLead(app(LmsPayloadBuilder::class)->build($lead), 'key-1');
    }],
    'already has the customer' => ['/api/fynnhub/v1/leads', 'post', 409, fn (TenantLmsClient $lms, Lead $lead) => $lms->createLead(['central_lead_id' => $lead->central_lead_id, 'data' => ['mobile_number' => '9876549999']], 'key-1')],
    'rejects a lead' => ['/api/fynnhub/v1/leads', 'post', 422, fn (TenantLmsClient $lms, Lead $lead) => $lms->createLead(['central_lead_id' => $lead->central_lead_id, 'data' => ['mobile_number' => '9876540000']], 'key-1')],
    'lists leads' => ['/api/fynnhub/v1/leads', 'get', 200, fn (TenantLmsClient $lms) => $lms->listLeads()],
    'shows a lead' => ['/api/fynnhub/v1/leads/{central_lead_id}', 'get', 200, function (TenantLmsClient $lms, Lead $lead) {
        $lms->createLead(app(LmsPayloadBuilder::class)->build($lead), 'key-1');

        return $lms->showLead($lead->central_lead_id);
    }],
    'lists a lead\'s events' => ['/api/fynnhub/v1/leads/{central_lead_id}/events', 'get', 200, fn (TenantLmsClient $lms, Lead $lead) => $lms->leadEvents($lead->central_lead_id)],
    'is healthy' => ['/api/fynnhub/v1/health', 'get', 200, fn (TenantLmsClient $lms) => $lms->health()],
    'lists who may work a lead' => ['/api/fynnhub/v1/assignment-candidates', 'get', 200, fn (TenantLmsClient $lms, Lead $lead) => $lms->assignmentCandidates($lead->central_lead_id)],
    'assigns a lead' => ['/api/fynnhub/v1/leads/{central_lead_id}/assignment', 'post', 200, fn (TenantLmsClient $lms, Lead $lead) => $lms->requestAssignment($lead->central_lead_id, ['lms_employee_id' => 'E-104'], 'key-2')],
    'refuses an employee' => ['/api/fynnhub/v1/leads/{central_lead_id}/assignment', 'post', 409, fn (TenantLmsClient $lms, Lead $lead) => $lms->requestAssignment($lead->central_lead_id, ['lms_employee_id' => 'E-9'], 'key-2')],
]);

it('sends test events as the contract documents them', function () {
    $schema = ['$ref' => '#/components/schemas/LmsEvent'];
    $lead = Lead::factory()->delivered()->create();

    expect(contractProblems(jsonFixture('lms/lead_assigned', ['CENTRAL_LEAD_ID' => $lead->central_lead_id]), $schema, true))->toBe([])
        ->and(contractProblems(lmsContract()['components']['schemas']['LmsEvent']['example'], $schema, true))->toBe([])
        ->and(contractProblems(['event_id' => 'evt-1', 'sequence' => '1', 'note' => 'x'], $schema, true))->toBe([
            'body.event_type is missing', 'body.occurred_at is missing', 'body.central_lead_id is missing', 'body.sequence is string, not integer', 'body.note is not documented',
        ]);
});

/**
 * Every status the LMS's code can store, as read from its repository at
 * da7a5c0 (2026-12-04): the lead and customer follow-up forms, the customer
 * record's status, and the customer's eligibility, journey, underwriting
 * and disbursal statuses.
 */
it('knows every status the LMS uses', function (string $field, array $values) {
    $this->seed(LmsStatusMappingSeeder::class);

    expect(array_values(array_diff($values, LmsStatusMapping::query()->where('field', $field)->pluck('lms_value')->all())))->toBe([]);
})->with([
    'lead follow-ups' => ['follow_up_status', ['Pending', 'Call Back', 'Interested', 'Bureau Check', 'Eligible', 'Not Interested', 'Busy', 'No Response', 'Not Eligible', 'Eligible for Other Bank', 'Dropped']],
    'customer follow-ups' => ['follow_up_status', ['Awaiting Low ROI', 'Awaiting PF Waiver', 'Converted', 'Delay Multifunding', 'Dropped', 'Journey Started', 'Lost', 'On Hold', 'Out of Station']],
    'records' => ['record_status', ['pending', 'review', 'approved', 'rejected']],
    'eligibility' => ['eligibility_status', ['eligible', 'not_eligible', 'consent_pending']],
    'journey' => ['journey_status', ['not_started', 'sfl', 'underwriting', 'approved', 'not_approved', 'sanctioned', 'carry_forward', 'dropped']],
    'underwriting' => ['underwriting_status', ['in_process', 'approved', 'rejected']],
    'disbursal' => ['disbursal_status', ['disbursed', 'carry_forward', 'dropped', 'on_hold']],
]);

it('reads a customer follow-up as an application, and only a final one as an outcome', function () {
    $this->seed(LmsStatusMappingSeeder::class);

    expect(LmsStatusMapping::query()->where('field', 'follow_up_status')->whereIn('lms_value', ['Awaiting Low ROI', 'Journey Started', 'Lost', 'On Hold'])->orderBy('lms_value')->get()->map(fn (LmsStatusMapping $mapping): array => [$mapping->lms_value, $mapping->milestone, $mapping->outcome])->all())->toBe([
        ['Awaiting Low ROI', LmsMilestone::Application, null],
        ['Journey Started', LmsMilestone::Application, null],
        ['Lost', null, LmsOutcome::Dropped],
        ['On Hold', null, LmsOutcome::OnHold],
    ]);
});
