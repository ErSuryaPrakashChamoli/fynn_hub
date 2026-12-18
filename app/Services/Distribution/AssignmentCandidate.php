<?php

namespace App\Services\Distribution;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * An employee the LMS says may work a lead, with the capacity figures and
 * the team the LMS reports. FLI never edits employees; it only reads this
 * list.
 */
final readonly class AssignmentCandidate
{
    public function __construct(
        public string $lmsEmployeeId,
        public string $name,
        public bool $isAvailable = true,
        public int $activeLeads = 0,
        public ?int $maxActiveLeads = null,
        public int $assignedToday = 0,
        public ?int $dailyLimit = null,
        public ?CarbonImmutable $joinedOn = null,
        public ?CarbonImmutable $lastAssignedAt = null,
        public ?float $rating = null,
        public ?string $team = null,
    ) {}

    /**
     * Builds a candidate from the LMS's JSON (contract L6), or null when the
     * entry has no employee ID.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $id = $data['lms_employee_id'] ?? null;

        if (! is_scalar($id) || trim((string) $id) === '') {
            return null;
        }

        return new self(
            lmsEmployeeId: (string) $id,
            name: is_string($data['name'] ?? null) && $data['name'] !== '' ? $data['name'] : (string) $id,
            isAvailable: ($data['available'] ?? true) !== false,
            activeLeads: max(0, (int) ($data['active_leads'] ?? 0)),
            maxActiveLeads: isset($data['max_active_leads']) ? max(0, (int) $data['max_active_leads']) : null,
            assignedToday: max(0, (int) ($data['assigned_today'] ?? 0)),
            dailyLimit: isset($data['daily_limit']) ? max(0, (int) $data['daily_limit']) : null,
            joinedOn: self::date($data['joined_on'] ?? null),
            lastAssignedAt: self::date($data['last_assigned_at'] ?? null),
            rating: is_numeric($data['rating'] ?? null) ? max(0.0, min(100.0, (float) $data['rating'])) : null,
            team: is_string($data['team'] ?? null) && trim($data['team']) !== '' ? mb_substr(trim($data['team']), 0, 100) : null,
        );
    }

    /**
     * Whether the LMS lists the employee in one of the teams, compared
     * without regard to case.
     *
     * @param  list<string>  $teams  as PolicyManager keeps them: trimmed, never empty
     */
    public function inTeam(array $teams): bool
    {
        $team = mb_strtolower((string) $this->team);

        foreach ($teams as $name) {
            if (mb_strtolower($name) === $team) {
                return true;
            }
        }

        return false;
    }

    /**
     * Available, under the active-lead limit and under today's limit.
     */
    public function hasCapacity(): bool
    {
        return $this->isAvailable
            && ($this->maxActiveLeads === null || $this->activeLeads < $this->maxActiveLeads)
            && ($this->dailyLimit === null || $this->assignedToday < $this->dailyLimit);
    }

    /**
     * L_i: the share of active-lead capacity still free (1 when the LMS sets
     * no limit, 0 when full).
     */
    public function workloadFactor(): float
    {
        if ($this->maxActiveLeads === null) {
            return 1.0;
        }

        if ($this->maxActiveLeads === 0) {
            return 0.0;
        }

        return max(0.0, 1 - $this->activeLeads / $this->maxActiveLeads);
    }

    /**
     * R_i: new joiners ramp up linearly over `$rampDays`, never below
     * `$floor`; an unknown joining date counts as fully ramped up.
     */
    public function rampUpFactor(int $rampDays, float $floor, ?CarbonImmutable $today = null): float
    {
        if ($this->joinedOn === null || $rampDays <= 0) {
            return 1.0;
        }

        $days = max(0, $this->joinedOn->startOfDay()->diffInDays(($today ?? CarbonImmutable::now())->startOfDay()));

        return max($floor, min(1.0, $days / $rampDays));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'lms_employee_id' => $this->lmsEmployeeId,
            'name' => $this->name,
            'available' => $this->isAvailable,
            'active_leads' => $this->activeLeads,
            'max_active_leads' => $this->maxActiveLeads,
            'assigned_today' => $this->assignedToday,
            'daily_limit' => $this->dailyLimit,
            'joined_on' => $this->joinedOn?->toDateString(),
            'last_assigned_at' => $this->lastAssignedAt?->toIso8601String(),
            'rating' => $this->rating,
            'team' => $this->team,
        ];
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
