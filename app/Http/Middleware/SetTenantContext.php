<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Panel tenant middleware (persistent, so it also runs on Livewire
 * requests): makes the organization in the URL the current tenant, and
 * limits a member with selected-workspace access to those workspaces.
 * Filament has already checked User::canAccessTenant() at this point.
 */
class SetTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();
        $user = Filament::auth()->user();

        if (! $tenant instanceof Organization || ! $user instanceof User) {
            abort(403);
        }

        $membership = $user->membershipIn($tenant);

        abort_if($membership === null, 403);

        TenantContext::set($tenant);
        TenantContext::restrictToWorkspaces($membership->visibleWorkspaceIds());

        return $next($request);
    }
}
