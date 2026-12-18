<?php

namespace App\Services\Distribution;

use App\Models\Lead;
use App\Services\Lms\LmsClient;

/**
 * Asks the organization's LMS who may work a lead (contract L6). The LMS is
 * the authority on employees, eligibility and capacity; a policy may only
 * narrow its list to some of the teams the LMS names.
 */
class CandidateDirectory
{
    public function __construct(private LmsClient $lms) {}

    /**
     * @param  list<string>  $teams  keep only employees the LMS lists in these teams; empty keeps all
     */
    public function for(Lead $lead, array $teams = []): CandidateLookup
    {
        if (! $this->lms->supportsAssignment()) {
            return new CandidateLookup(problem: 'The LMS does not offer eligible employees yet (contract L6).');
        }

        $response = $this->lms->assignmentCandidates((string) $lead->central_lead_id, [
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

        if ($teams === []) {
            return new CandidateLookup($candidates);
        }

        $inTeams = array_values(array_filter($candidates, fn (AssignmentCandidate $candidate): bool => $candidate->inTeam($teams)));

        return new CandidateLookup($inTeams, teams: $teams, outsideTeams: count($candidates) - count($inTeams));
    }
}
