<?php

namespace App\Services\Distribution;

/**
 * The LMS's eligible employees for a lead, or why they could not be read.
 */
final readonly class CandidateLookup
{
    /**
     * @param  list<AssignmentCandidate>  $candidates
     */
    public function __construct(public array $candidates = [], public ?string $problem = null) {}
}
