<?php

namespace App\Services\Distribution\Factors;

use App\Models\LeadLmsState;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Each employee's LMS-confirmed results over a recent window, loaded once
 * per decision: leads assigned, approved and disbursed. It covers the
 * employees of one LMS, as two LMSs may give different people one id.
 */
final class PerformanceHistory
{
    /**
     * @param  array<string, array{assigned: int, approved: int, disbursed: int}>  $byEmployee
     */
    public function __construct(public readonly array $byEmployee, public readonly int $minimumSample = 5) {}

    /**
     * Results over the look-back ending now, or ending at $asOf as they
     * stood then: leads created before it, approvals and disbursements
     * recorded before it (for a historical replay).
     *
     * @param  int  $lmsScope  whose LMS: 0 the organization's, otherwise the client's whose own it is
     */
    public static function load(int $lookbackDays, int $minimumSample = 5, ?CarbonInterface $asOf = null, int $lmsScope = 0): self
    {
        $end = $asOf === null ? null : CarbonImmutable::instance($asOf)->utc();
        $outcomeBefore = fn (string $column): string => $end === null
            ? "CASE WHEN {$column} IS NOT NULL THEN 1 ELSE 0 END"
            : "CASE WHEN {$column} IS NOT NULL AND {$column} < ? THEN 1 ELSE 0 END";

        $rows = LeadLmsState::query()
            ->join('leads', 'leads.id', '=', 'lead_lms_states.lead_id')
            ->where('leads.lms_scope', $lmsScope)
            ->whereNotNull('assignee_lms_id')
            ->where('lead_lms_states.created_at', '>=', ($end ?? now())->subDays($lookbackDays))
            ->when($end !== null, fn ($query) => $query->where('lead_lms_states.created_at', '<', $end))
            ->selectRaw(
                'assignee_lms_id, COUNT(*) as assigned, SUM('.$outcomeBefore('lead_lms_states.approved_at').') as approved, SUM('.$outcomeBefore('lead_lms_states.disbursed_at').') as disbursed',
                $end === null ? [] : [$end, $end],
            )
            ->groupBy('assignee_lms_id')
            ->toBase()
            ->get();

        $byEmployee = [];

        foreach ($rows as $row) {
            $byEmployee[(string) $row->assignee_lms_id] = ['assigned' => (int) $row->assigned, 'approved' => (int) $row->approved, 'disbursed' => (int) $row->disbursed];
        }

        return new self($byEmployee, $minimumSample);
    }

    /**
     * A rate in percent, or the neutral 50 when the sample is too small to
     * judge (so new employees are neither favoured nor starved).
     */
    public function rate(string $employeeId, string $outcome): float
    {
        $stats = $this->byEmployee[$employeeId] ?? ['assigned' => 0, 'approved' => 0, 'disbursed' => 0];

        if ($stats['assigned'] < $this->minimumSample) {
            return 50.0;
        }

        return min(100.0, $stats[$outcome] / $stats['assigned'] * 100);
    }
}
