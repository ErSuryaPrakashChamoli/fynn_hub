<?php

namespace App\Services\Distribution;

use App\Models\DistributionPolicyVersion;
use App\Models\Lead;

/**
 * What a strategy needs to route one lead.
 */
final readonly class RoutingContext
{
    /**
     * @param  list<string>  $excludedEmployeeIds  employees the LMS already refused for this lead
     */
    public function __construct(
        public Lead $lead,
        public ?DistributionPolicyVersion $version,
        public array $excludedEmployeeIds = [],
        public int $attempt = 1,
    ) {}

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->version?->setting($key, $default) ?? $default;
    }

    /**
     * The teams the policy limits employees to; empty for every team.
     *
     * @return list<string>
     */
    public function teams(): array
    {
        return array_values(array_map(strval(...), (array) $this->setting('teams', [])));
    }
}
