<?php

namespace App\Services\Lms;

use App\Enums\DecisionOutcome;
use App\Enums\IntegrationType;
use App\Models\DistributionDecision;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LmsEmployee;
use App\Services\Distribution\AssignmentCandidate;
use App\Services\Outbound\RemoteResponse;
use App\Support\Tenancy\WorkspaceScope;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * SIMULATION ONLY. An in-process stand-in for the LMS API, used by an
 * organization whose LMS connection uses the "simulated" provider (never in
 * production). It follows the contract in docs/api/openapi.yaml; it proves
 * FLI's side, never the real LMS.
 *
 * Scenarios by the last four digits of the mobile number:
 * 0000 rejected (422), 9999 duplicate (409), 5000 LMS unavailable (503),
 * anything else accepted (201). Every reply carries "simulated": true.
 *
 * Assignment (L6–L7): the organization's known LMS employees are the
 * candidates. Their capacity comes from the connection's `simulation`
 * settings (`max_active_leads`, default 25; `daily_limit`, default 20;
 * `unavailable`, a list of employee IDs; `teams`, team names by employee
 * ID) and from FLI's own records of open leads and confirmed assignments.
 * Only the employees and leads of the connection's own LMS count.
 */
class FakeLmsClient implements LmsClient
{
    private const string CachePrefix = 'fynnhub:fake-lms:';

    private ?IntegrationConnection $given = null;

    /**
     * This simulator, as the LMS of the connection.
     */
    public function through(IntegrationConnection $connection): self
    {
        $client = clone $this;
        $client->given = $connection;

        return $client;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createLead(array $payload, string $idempotencyKey): RemoteResponse
    {
        $stored = Cache::get(self::CachePrefix.'key:'.$idempotencyKey);

        if (is_array($stored)) {
            return new RemoteResponse(200, [...$stored, 'replayed' => true, 'simulated' => true], 5);
        }

        $mobile = (string) data_get($payload, 'data.mobile_number', '');

        $response = match (substr($mobile, -4)) {
            '0000' => new RemoteResponse(422, ['accepted' => false, 'reason_codes' => ['invalid_mobile'], 'message' => 'Simulated rejection.', 'simulated' => true], 5, 'LMS answered 422: Simulated rejection.'),
            '9999' => new RemoteResponse(409, ['accepted' => false, 'duplicate' => true, 'lms_record_type' => 'ai_customer_record', 'lms_record_id' => 'SIM-DUP-'.substr($mobile, -4), 'simulated' => true], 5, 'LMS answered 409.'),
            '5000' => new RemoteResponse(503, ['message' => 'Simulated outage.', 'simulated' => true], 5, 'LMS answered 503: Simulated outage.'),
            default => null,
        };

        if ($response !== null) {
            return $response;
        }

        $record = [
            'accepted' => true,
            'central_lead_id' => $payload['central_lead_id'] ?? null,
            'lms_record_type' => 'ai_customer_record',
            'lms_record_id' => 'SIM-'.Str::upper(Str::random(8)),
            'warnings' => [],
        ];

        Cache::put(self::CachePrefix.'key:'.$idempotencyKey, $record, now()->addDay());
        Cache::put(self::CachePrefix.'lead:'.$record['central_lead_id'], [...Arr::except($record, ['accepted', 'warnings']), 'sequence' => 0, 'state' => ['record_status' => 'pending']], now()->addDay());

        $assignment = data_get($payload, 'assignment.mode') === 'requested'
            ? $this->assign((string) data_get($payload, 'assignment.requested_lms_employee_id'))
            : null;

        return new RemoteResponse(201, [...$record, ...($assignment === null ? [] : ['assignment' => $assignment]), 'simulated' => true], 5);
    }

    public function showLead(string $centralLeadId): RemoteResponse
    {
        $record = Cache::get(self::CachePrefix.'lead:'.$centralLeadId);

        return is_array($record)
            ? new RemoteResponse(200, [...$record, 'simulated' => true], 5)
            : new RemoteResponse(404, ['message' => 'Not found.', 'simulated' => true], 5, 'LMS answered 404.');
    }

    public function listLeads(?CarbonInterface $updatedSince = null, ?string $cursor = null, int $limit = 100): RemoteResponse
    {
        return new RemoteResponse(200, ['data' => [], 'next_cursor' => null, 'simulated' => true], 5);
    }

    public function leadEvents(string $centralLeadId, int $afterSequence = 0): RemoteResponse
    {
        return new RemoteResponse(200, ['data' => [], 'simulated' => true], 5);
    }

    public function health(): RemoteResponse
    {
        return new RemoteResponse(200, ['status' => 'ok', 'simulated' => true], 5);
    }

    public function supportsAssignment(): bool
    {
        return true;
    }

    public function assignmentCandidates(string $centralLeadId, array $criteria = []): RemoteResponse
    {
        return new RemoteResponse(200, [
            'candidates' => array_map(fn (AssignmentCandidate $candidate): array => $candidate->toArray(), $this->candidates()),
            'simulated' => true,
        ], 5);
    }

    public function requestAssignment(string $centralLeadId, array $payload, string $idempotencyKey): RemoteResponse
    {
        $employeeId = $payload['lms_employee_id'] ?? null;

        if ($employeeId === null) {
            $first = collect($this->candidates())->first(fn (AssignmentCandidate $candidate): bool => $candidate->hasCapacity());
            $employeeId = $first?->lmsEmployeeId;
        }

        $result = $this->assign((string) $employeeId);

        return $result['status'] === 'assigned'
            ? new RemoteResponse(200, ['assigned' => true, 'assignee' => $result['assignee'], 'simulated' => true], 5)
            : new RemoteResponse(409, ['assigned' => false, 'reason_code' => $result['reason_code'], 'message' => $result['message'], 'simulated' => true], 5, 'LMS answered 409: '.$result['message']);
    }

    /**
     * @return array{status: string, assignee?: array{lms_employee_id: string, name: string}, reason_code?: string, message?: string}
     */
    private function assign(string $employeeId): array
    {
        $candidate = collect($this->candidates())->first(fn (AssignmentCandidate $candidate): bool => $candidate->lmsEmployeeId === $employeeId);

        if ($candidate === null) {
            return ['status' => 'rejected', 'reason_code' => 'not_eligible', 'message' => 'Simulated: this employee may not work the lead.'];
        }

        if (! $candidate->hasCapacity()) {
            return ['status' => 'rejected', 'reason_code' => 'capacity', 'message' => 'Simulated: the employee has no free capacity.'];
        }

        return ['status' => 'assigned', 'assignee' => ['lms_employee_id' => $candidate->lmsEmployeeId, 'name' => $candidate->name]];
    }

    /**
     * @return list<AssignmentCandidate>
     */
    private function candidates(): array
    {
        $connection = $this->given ?? IntegrationConnection::forCurrentTenant(IntegrationType::Lms);
        $scope = $connection?->scope() ?? 0;
        $simulation = (array) ($connection?->setting('simulation') ?? []);
        $leads = Lead::query()->withoutGlobalScope(WorkspaceScope::class)->where('lms_scope', $scope)->select('id');
        $unavailable = array_map(strval(...), (array) ($simulation['unavailable'] ?? []));

        $active = LeadLmsState::query()->whereIn('lead_id', clone $leads)->whereNotNull('assignee_lms_id')->whereNull('disbursed_at')
            ->selectRaw('assignee_lms_id, COUNT(*) as total')->groupBy('assignee_lms_id')->pluck('total', 'assignee_lms_id');
        $confirmed = DistributionDecision::query()->whereIn('lead_id', clone $leads)->where('outcome', DecisionOutcome::Confirmed)
            ->selectRaw('confirmed_lms_employee_id, MAX(resolved_at) as last_at, SUM(CASE WHEN resolved_at >= ? THEN 1 ELSE 0 END) as today', [today()])
            ->groupBy('confirmed_lms_employee_id')->get()->keyBy('confirmed_lms_employee_id');

        return LmsEmployee::query()->where('lms_scope', $scope)->orderBy('lms_employee_id')->get()
            ->map(fn (LmsEmployee $employee): AssignmentCandidate => new AssignmentCandidate(
                lmsEmployeeId: $employee->lms_employee_id,
                name: $employee->name,
                isAvailable: ! in_array($employee->lms_employee_id, $unavailable, true),
                activeLeads: (int) ($active[$employee->lms_employee_id] ?? 0),
                maxActiveLeads: (int) ($simulation['max_active_leads'] ?? 25),
                assignedToday: (int) ($confirmed[$employee->lms_employee_id]->today ?? 0),
                dailyLimit: (int) ($simulation['daily_limit'] ?? 20),
                joinedOn: $employee->created_at?->toImmutable(),
                lastAssignedAt: isset($confirmed[$employee->lms_employee_id]) ? CarbonImmutable::parse($confirmed[$employee->lms_employee_id]->last_at) : null,
                team: is_string($simulation['teams'][$employee->lms_employee_id] ?? null) ? $simulation['teams'][$employee->lms_employee_id] : null,
            ))
            ->values()
            ->all();
    }
}
