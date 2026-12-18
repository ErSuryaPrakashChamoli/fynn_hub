<?php

namespace App\Services\Distribution;

use App\Enums\AssignmentStatus;
use App\Enums\DecisionOutcome;
use App\Enums\IntegrationType;
use App\Enums\PoolEntryStatus;
use App\Enums\StatusHistoryKind;
use App\Models\DistributionDecision;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Models\LeadPoolEntry;
use App\Models\LmsEmployee;
use App\Services\Leads\LeadTimeline;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\WorkspaceScope;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Claims a pooled lead for an employee. Exactly one claim wins: the claim
 * is a single conditional UPDATE on a row that is still open and not yet
 * expired, so concurrent claimers cannot both succeed. The employee's daily
 * and pending-claim limits are checked under a per-employee lock in the
 * same transaction. The winner's assignment is then requested from the LMS,
 * which confirms it.
 */
class PoolClaimService
{
    public function __construct(private DistributionEngine $engine, private LeadTimeline $timeline) {}

    /**
     * The leads the calling LMS may show and claim: those that belong with
     * it. A caller limited to one client that has an LMS of its own is that
     * LMS; any other caller is the organization's.
     *
     * @return Builder<Lead>
     */
    public function leadsOfCaller(): Builder
    {
        return Lead::query()->servedBy(IntegrationType::Lms, $this->callerScope());
    }

    private function callerScope(): int
    {
        $workspaceIds = TenantContext::workspaceIds();

        return $workspaceIds !== null && count($workspaceIds) === 1 ? IntegrationConnection::scopeOf(IntegrationType::Lms, $workspaceIds[0]) : 0;
    }

    public function claim(string $centralLeadId, string $lmsEmployeeId, ?string $employeeName = null): PoolClaimResult
    {
        $lead = $this->leadsOfCaller()->where('central_lead_id', $centralLeadId)->first();

        if ($lead === null) {
            return PoolClaimResult::lost('not_found');
        }

        $entry = LeadPoolEntry::query()->where('lead_id', $lead->getKey())->where('status', PoolEntryStatus::Open)->with('decision.policyVersion')->latest('id')->first();

        if ($entry === null) {
            return PoolClaimResult::lost($lead->poolEntries()->where('status', PoolEntryStatus::Claimed)->exists() ? 'already_claimed' : 'not_open');
        }

        if ($entry->expires_at->isPast()) {
            return PoolClaimResult::lost('expired');
        }

        try {
            return Cache::lock('fli:pool-claimer:'.TenantContext::id().':'.sha1(LmsEmployee::key($lead->currentLmsScope(), $lmsEmployeeId)), 10)
                ->block(5, fn (): PoolClaimResult => DB::transaction(fn (): PoolClaimResult => $this->claimEntry($lead, $entry, $lmsEmployeeId, $employeeName)));
        } catch (LockTimeoutException) {
            return PoolClaimResult::lost('busy');
        }
    }

    private function claimEntry(Lead $lead, LeadPoolEntry $entry, string $lmsEmployeeId, ?string $employeeName): PoolClaimResult
    {
        $version = $entry->decision?->policyVersion;
        $dailyLimit = $version?->setting('daily_claim_limit');
        $pendingLimit = (int) ($version?->setting('max_pending_claims', 3) ?? 3);
        $colleagues = fn (Builder $query): Builder => $query->withoutGlobalScope(WorkspaceScope::class)->where('lms_scope', $lead->currentLmsScope());
        $startOfDay = now(TenantContext::organization()?->timezone ?? config('app.timezone'))->startOfDay()->utc();

        if ($dailyLimit !== null && LeadPoolEntry::query()->whereHas('lead', $colleagues)->where('claimed_by_lms_employee_id', $lmsEmployeeId)->where('claimed_at', '>=', $startOfDay)->count() >= (int) $dailyLimit) {
            return PoolClaimResult::lost('daily_limit');
        }

        $pending = DistributionDecision::query()
            ->whereHas('lead', $colleagues)
            ->where('outcome', DecisionOutcome::Claimed)
            ->where('requested_lms_employee_id', $lmsEmployeeId)
            ->count();

        if ($pending >= $pendingLimit) {
            return PoolClaimResult::lost('pending_limit');
        }

        $won = LeadPoolEntry::query()
            ->whereKey($entry->getKey())
            ->where('status', PoolEntryStatus::Open)
            ->where('expires_at', '>', now())
            ->update([
                'status' => PoolEntryStatus::Claimed,
                'claimed_by_lms_employee_id' => $lmsEmployeeId,
                'claimed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($won !== 1) {
            return PoolClaimResult::lost('already_claimed');
        }

        $decision = $entry->decision;
        $decision->forceFill([
            'outcome' => DecisionOutcome::Claimed,
            'requested_lms_employee_id' => $lmsEmployeeId,
            'requested_employee_name' => $employeeName === null ? null : Str::limit($employeeName, 250, ''),
        ])->save();

        $lead->forceFill(['assignment_status' => AssignmentStatus::Claimed])->save();
        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Claimed from the pool by '.($employeeName ?? $lmsEmployeeId), AssignmentStatus::Pooled->value, AssignmentStatus::Claimed->value, 'Waiting for the LMS to confirm.');

        $this->engine->requestAssignment($decision);

        return PoolClaimResult::won($decision);
    }
}
