<?php

namespace App\Support\Tenancy;

use App\Models\Organization;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Context;

/**
 * The organization (tenant) the current request, job or command works for.
 *
 * It lives in Laravel's hidden Context, so it is captured with every queued
 * job dispatched while it is set and restored when that job runs. Entry
 * points set it: the panel (from the URL), the API (from the API client),
 * jobs (from their record) and commands (per organization). With no tenant
 * set, tenant-owned queries are unscoped: that is system work only.
 *
 * A member limited to some client workspaces also carries those workspace
 * ids, which scope workspace-owned data such as leads.
 */
final class TenantContext
{
    private const string OrganizationKey = 'fli.tenant.organization_id';

    private const string WorkspacesKey = 'fli.tenant.workspace_ids';

    public static function id(): ?int
    {
        $id = Context::getHidden(self::OrganizationKey);

        return is_int($id) ? $id : null;
    }

    public static function organization(): ?Organization
    {
        $id = self::id();

        return $id === null ? null : Organization::query()->find($id);
    }

    /**
     * The current organization's timezone, in which days and times are
     * shown and schedules run; the application's outside an organization.
     */
    public static function timezone(): string
    {
        return self::organization()?->timezone ?? (string) config('app.timezone');
    }

    /**
     * The currency the current organization's leads and loans are in; the
     * platform's default outside an organization.
     */
    public static function currency(): string
    {
        return self::organization()?->currency() ?? (string) config('fynnhub.default_currency');
    }

    public static function has(): bool
    {
        return self::id() !== null;
    }

    public static function set(Organization|int|null $organization): void
    {
        $id = $organization instanceof Organization ? $organization->getKey() : $organization;

        if ($id === null) {
            self::forget();

            return;
        }

        Context::addHidden(self::OrganizationKey, (int) $id);
        Context::forgetHidden(self::WorkspacesKey);
    }

    public static function forget(): void
    {
        Context::forgetHidden([self::OrganizationKey, self::WorkspacesKey]);
    }

    /**
     * Limit workspace-owned data to these workspaces; null removes the limit.
     *
     * @param  list<int>|null  $workspaceIds
     */
    public static function restrictToWorkspaces(?array $workspaceIds): void
    {
        if ($workspaceIds === null) {
            Context::forgetHidden(self::WorkspacesKey);

            return;
        }

        Context::addHidden(self::WorkspacesKey, array_values(array_map(intval(...), $workspaceIds)));
    }

    /**
     * The workspaces the current member is limited to, or null for all.
     *
     * @return list<int>|null
     */
    public static function workspaceIds(): ?array
    {
        $ids = Context::getHidden(self::WorkspacesKey);

        return is_array($ids) ? $ids : null;
    }

    /**
     * Run a callback as the given organization (null: as the system), then
     * restore whatever was set before. Inside the panel its tenant moves
     * along: the panel limits queries to its tenant and gives it every new
     * record, also when the work is for another organization.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function run(Organization|int|null $organization, Closure $callback): mixed
    {
        $previousOrganization = self::id();
        $previousWorkspaces = self::workspaceIds();
        $panelTenant = Filament::getTenant();

        self::set($organization);

        if ($panelTenant !== null && $panelTenant->getKey() !== self::id()) {
            Filament::setTenant(self::organization(), isQuiet: true);
        }

        try {
            return $callback();
        } finally {
            self::set($previousOrganization);
            self::restrictToWorkspaces($previousWorkspaces);

            if ($panelTenant !== null) {
                Filament::setTenant($panelTenant, isQuiet: true);
            }
        }
    }

    /**
     * Run a callback once for every active organization, inside its tenant.
     *
     * @param  Closure(Organization): void  $callback
     */
    public static function each(Closure $callback): void
    {
        self::run(null, function () use ($callback): void {
            Organization::query()->active()->orderBy('id')->each(
                fn (Organization $organization) => self::run($organization, fn () => $callback($organization)),
            );
        });
    }
}
