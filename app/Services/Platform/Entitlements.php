<?php

namespace App\Services\Platform;

use App\Enums\Feature;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;

/**
 * What an organization's plan allows: features, and how much of each limit
 * is used. Screens and services ask this class, never the plan name.
 */
class Entitlements
{
    public function __construct(private UsageMeter $usage) {}

    public function allows(Feature $feature, ?Organization $organization = null): bool
    {
        $organization ??= TenantContext::organization();

        return $organization?->plan?->includes($feature) === true;
    }

    public function seatLimit(Organization $organization): ?int
    {
        return $organization->plan->limit('seats');
    }

    /**
     * Active members plus pending invitations: an invitation holds a seat.
     */
    public function seatsUsed(Organization $organization): int
    {
        $members = Membership::query()->where('organization_id', $organization->getKey())->where('is_active', true)->count();

        $invitations = Invitation::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $organization->getKey())
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->count();

        return $members + $invitations;
    }

    public function canAddSeat(Organization $organization): bool
    {
        $limit = $this->seatLimit($organization);

        return $limit === null || $this->seatsUsed($organization) < $limit;
    }

    public function canAddWorkspace(Organization $organization): bool
    {
        $limit = $organization->plan->limit('workspaces');

        if ($limit === null) {
            return true;
        }

        return Workspace::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->where('status', 'active')->count() < $limit;
    }

    public function leadsThisMonth(Organization $organization): int
    {
        return $this->usage->current(UsageMeter::Leads, $organization->getKey());
    }

    /**
     * Whether the organization is past its monthly lead allowance. Leads are
     * never refused for this: losing a customer's lead is worse than an
     * overage, so intake records it and raises an alert instead.
     */
    public function isOverLeadAllowance(Organization $organization): bool
    {
        $limit = $organization->plan->limit('leads_per_month');

        return $limit !== null && $this->leadsThisMonth($organization) > $limit;
    }
}
