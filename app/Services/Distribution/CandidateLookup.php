<?php

namespace App\Services\Distribution;

/**
 * The LMS's eligible employees for a lead, or why they could not be read.
 * With teams, only the employees of those teams.
 */
final readonly class CandidateLookup
{
    /**
     * @param  list<AssignmentCandidate>  $candidates
     * @param  list<string>  $teams  the teams the employees were limited to
     * @param  int  $outsideTeams  eligible employees left out for their team
     */
    public function __construct(public array $candidates = [], public ?string $problem = null, public array $teams = [], public int $outsideTeams = 0) {}

    /**
     * Why no listed employee can take the lead.
     */
    public function nobodyFree(): string
    {
        if ($this->teams === []) {
            return 'No eligible employee has free capacity.';
        }

        $outside = match ($this->outsideTeams) {
            0 => '',
            1 => ' 1 other eligible employee is not in these teams.',
            default => " {$this->outsideTeams} other eligible employees are not in these teams.",
        };

        return 'No eligible employee of the teams '.implode(', ', $this->teams).' has free capacity.'.$outside;
    }
}
