<?php

namespace App\Services\Distribution;

use Carbon\CarbonImmutable;

/**
 * A strategy's answer: request this employee, publish to a pool, leave
 * the lead to the LMS, or explain why it could not route.
 */
final readonly class StrategyResult
{
    public const string Assign = 'assign';

    public const string Pool = 'pool';

    public const string LeaveToLms = 'leave_to_lms';

    public const string Unavailable = 'unavailable';

    public const string NoCandidate = 'no_candidate';

    /**
     * @param  list<array<string, mixed>>  $candidates
     */
    private function __construct(
        public string $kind,
        public ?AssignmentCandidate $candidate = null,
        public ?float $probability = null,
        public array $candidates = [],
        public ?string $pool = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $reason = null,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $candidates
     */
    public static function assign(AssignmentCandidate $candidate, array $candidates, ?float $probability = null, ?string $reason = null): self
    {
        return new self(self::Assign, $candidate, $probability, $candidates, reason: $reason);
    }

    public static function pool(string $pool, CarbonImmutable $expiresAt): self
    {
        return new self(self::Pool, pool: $pool, expiresAt: $expiresAt);
    }

    public static function leaveToLms(?string $reason = null): self
    {
        return new self(self::LeaveToLms, reason: $reason);
    }

    public static function unavailable(string $reason): self
    {
        return new self(self::Unavailable, reason: $reason);
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     */
    public static function noCandidate(string $reason, array $candidates = []): self
    {
        return new self(self::NoCandidate, candidates: $candidates, reason: $reason);
    }
}
