<?php

namespace Database\Seeders\Demo;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\CustomRole;
use App\Models\Membership;
use App\Models\PlanPrice;
use App\Services\Platform\CustomRoles;
use App\Services\Platform\Departments;
use App\Services\Platform\MembershipManager;
use App\Support\Tenancy\TenantContext;

/**
 * Administration: members in each role, the agency's own roles,
 * departments, what people cost, and an open invitation.
 */
class TeamSeeder extends DemoModuleSeeder
{
    /**
     * Key => [name, role or own role's name, cost an hour, hours a week].
     *
     * @var array<string, array{string, UserRole|string, int, int}>
     */
    private const array Team = [
        'admin' => ['Karan Mehta', UserRole::Admin, 900, 40],
        'operations' => ['Neha Kulkarni', UserRole::Operations, 600, 40],
        'manager' => ['Arjun Nair', UserRole::AccountManager, 850, 40],
        'analyst' => ['Priya Iyer', UserRole::Analyst, 700, 40],
        'integrations' => ['Dev Patel', UserRole::IntegrationAdmin, 800, 20],
        'auditor' => ['Sana Qureshi', UserRole::Auditor, 500, 10],
        'employee' => ['Imran Shaikh', UserRole::Employee, 400, 40],
        'marketing' => ['Vikram Rao', 'Marketing manager', 950, 40],
        'writer' => ['Meera Joshi', 'Content writer', 450, 40],
        'designer' => ['Rohan Das', 'Graphic designer', 500, 40],
        'social' => ['Tara Singh', 'Social media executive', 420, 40],
    ];

    public function guide(): array
    {
        return [
            'Administration → Members, Roles, Departments, Invitations' => '12 people in every role, 7 own roles, 4 departments, 1 open invitation',
            'Administration → Plan Prices' => 'For platform administrators: sample prices for the whole platform, added only where none were set. Change them before you sell',
        ];
    }

    public function run(): void
    {
        $organization = TenantContext::organization();
        $owner = $this->member('owner');
        $members = app(MembershipManager::class);

        app(CustomRoles::class)->installStandardRoles($owner);

        foreach (self::Team as $key => [$name, $role, $cost, $hours]) {
            $ownRole = is_string($role) ? CustomRole::query()->where('name', $role)->firstOrFail() : null;
            $user = $this->at($this->daysAgo(88), fn () => $members->createMember(
                $organization,
                ['name' => $name, 'email' => self::email($key), 'password' => $owner->password],
                $ownRole === null ? $role : UserRole::Custom,
                WorkspaceAccess::All,
                [],
                true,
                $owner,
                $ownRole,
            ));
            $user->forceFill(['email_verified_at' => now()])->save();

            Membership::query()->where('user_id', $user->getKey())->where('organization_id', $organization->getKey())
                ->update(['hourly_cost' => $cost, 'weekly_capacity_hours' => $hours]);
        }

        Membership::query()->where('user_id', $owner->getKey())->where('organization_id', $organization->getKey())
            ->update(['hourly_cost' => 1200, 'weekly_capacity_hours' => 40]);

        $departments = app(Departments::class);

        foreach ([
            'Client servicing' => ['manager', ['manager', 'admin']],
            'Creative' => ['designer', ['designer', 'writer']],
            'Performance marketing' => ['marketing', ['marketing', 'social', 'analyst']],
            'Operations' => ['operations', ['operations', 'integrations', 'employee']],
        ] as $name => [$head, $people]) {
            $departments->save(null, $name, $this->member($head)->getKey(), array_map(fn (string $key): int => $this->member($key)->getKey(), $people), $owner);
        }

        $members->invite($organization, self::email('new.joiner'), UserRole::Analyst, WorkspaceAccess::All, [], $owner);

        // What the platform charges for its plans, unless already decided.
        foreach ([[Plan::Business, 5000], [Plan::Agency, 15000]] as [$plan, $monthly]) {
            PlanPrice::query()->firstOrCreate(['plan' => $plan, 'billing_interval' => BillingInterval::Monthly, 'currency' => 'INR'], ['amount' => $monthly]);
            PlanPrice::query()->firstOrCreate(['plan' => $plan, 'billing_interval' => BillingInterval::Yearly, 'currency' => 'INR'], ['amount' => $monthly * 10]);
        }
    }
}
