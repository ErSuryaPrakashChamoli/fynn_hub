<?php

namespace App\Services\Distribution;

use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Services\Lms\TenantLmsClient;

/**
 * Asks the LMS a lead belongs with who may work it (contract L6). The LMS is
 * the authority on employees, eligibility and capacity; a policy may only
 * narrow its list to some of the teams the LMS names. The team the LMS
 * lists a known employee in is recorded with them, for reports by team.
 */
class CandidateDirectory
{
    public function __construct(private TenantLmsClient $lms) {}

    /**
     * @param  list<string>  $teams  keep only employees the LMS lists in these teams; empty keeps all
     */
    public function for(Lead $lead, array $teams = []): CandidateLookup
    {
        $lms = $this->lms->forLead($lead);

        if (! $lms->supportsAssignment()) {
            return new CandidateLookup(problem: 'The LMS does not offer eligible employees yet (contract L6).');
        }

        $response = $lms->assignmentCandidates((string) $lead->central_lead_id, [
            'product' => $lead->product?->code,
            'pincode' => $lead->pincode,
            'city' => $lead->city,
            'workspace' => $lead->workspace?->slug,
        ]);

        if (! $response->successful()) {
            return new CandidateLookup(problem: 'The LMS did not return eligible employees: '.($response->error ?? 'HTTP '.$response->status));
        }

        $candidates = [];

        foreach ((array) $response->get('candidates', []) as $row) {
            $candidate = is_array($row) ? AssignmentCandidate::fromArray($row) : null;

            if ($candidate !== null) {
                $candidates[] = $candidate;
            }
        }

        $this->recordTeams($lead->currentLmsScope(), $candidates);

        if ($teams === []) {
            return new CandidateLookup($candidates);
        }

        $inTeams = array_values(array_filter($candidates, fn (AssignmentCandidate $candidate): bool => $candidate->inTeam($teams)));

        return new CandidateLookup($inTeams, teams: $teams, outsideTeams: count($candidates) - count($inTeams));
    }

    /**
     * Each known employee's team as the LMS lists it now; an employee it
     * lists without a team keeps the last one it named.
     *
     * @param  list<AssignmentCandidate>  $candidates
     */
    private function recordTeams(int $lmsScope, array $candidates): void
    {
        $teams = [];

        foreach ($candidates as $candidate) {
            if ($candidate->team !== null) {
                $teams[$candidate->lmsEmployeeId] = $candidate->team;
            }
        }

        if ($teams === []) {
            return;
        }

        $known = LmsEmployee::query()->where('lms_scope', $lmsScope)->whereIn('lms_employee_id', array_map(strval(...), array_keys($teams)))->pluck('team', 'lms_employee_id');

        foreach ($known as $id => $team) {
            if ($team !== $teams[$id]) {
                LmsEmployee::query()->where('lms_scope', $lmsScope)->where('lms_employee_id', (string) $id)->update(['team' => $teams[$id]]);
            }
        }
    }
}
