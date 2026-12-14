<?php

namespace App\Services\Distribution;

use App\Models\DistributionDecision;

final readonly class PoolClaimResult
{
    /**
     * Reasons a claim loses.
     *
     * @var array<string, string>
     */
    public const array Reasons = [
        'not_found' => 'No such lead.',
        'not_open' => 'The lead is not in a pool.',
        'expired' => 'The claim window has ended.',
        'already_claimed' => 'Someone else claimed the lead first.',
        'daily_limit' => 'The employee reached today\'s claim limit.',
        'pending_limit' => 'The employee has too many claims waiting for the LMS.',
        'busy' => 'Another claim by this employee is in progress; try again.',
    ];

    private function __construct(public bool $won, public ?string $reason = null, public ?DistributionDecision $decision = null) {}

    public static function won(DistributionDecision $decision): self
    {
        return new self(true, decision: $decision);
    }

    public static function lost(string $reason): self
    {
        return new self(false, $reason);
    }

    public function message(): string
    {
        return $this->won ? 'Claimed. Waiting for the LMS to confirm the assignment.' : (self::Reasons[$this->reason] ?? (string) $this->reason);
    }
}
