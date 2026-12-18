<?php

namespace App\Services\Platform;

use App\Enums\Feature;
use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Subscription;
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

        return ! $this->isInGrace($organization) && ($limit === null || $this->seatsUsed($organization) < $limit);
    }

    public function canAddWorkspace(Organization $organization): bool
    {
        $limit = $organization->plan->limit('workspaces');

        return ! $this->isInGrace($organization) && ($limit === null || $this->workspacesUsed($organization) < $limit);
    }

    public function workspacesUsed(Organization $organization): int
    {
        return Workspace::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->where('status', 'active')->count();
    }

    /**
     * Whether the subscription is unpaid and in its grace period: the team
     * works on, but adds no members or workspaces.
     */
    public function isInGrace(Organization $organization): bool
    {
        return Subscription::query()->where('organization_id', $organization->getKey())->where('status', SubscriptionStatus::Grace)->exists();
    }

    /**
     * Why no member (or workspace) can be added, for the person adding one.
     */
    public function refusalToAdd(Organization $organization, string $planFull): string
    {
        return $this->isInGrace($organization) ? 'Your subscription is unpaid. Pay for a plan before adding more.' : $planFull;
    }

    /**
     * What keeps the organization from fitting a plan, in sentences for its
     * owner; empty when it fits.
     *
     * @return list<string>
     */
    public function problemsWith(Organization $organization, Plan $plan): array
    {
        $used = [
            'seats' => [$this->seatsUsed($organization), 'members and open invitations'],
            'workspaces' => [$this->workspacesUsed($organization), 'active workspaces'],
            'leads_per_month' => [$this->leadsThisMonth($organization), 'leads this month'],
        ];

        $problems = [];

        foreach ($used as $limit => [$count, $what]) {
            $allowed = $plan->limit($limit);

            if ($allowed !== null && $count > $allowed) {
                $problems[] = sprintf('You have %s %s; it allows %s.', number_format($count), $what, number_format($allowed));
            }
        }

        return $problems;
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
