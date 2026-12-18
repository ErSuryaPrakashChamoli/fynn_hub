<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Models\User;
use App\Services\Platform\OrganizationSecurity;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Panel tenant middleware (persistent, so it also runs on Livewire
 * requests, after SetTenantContext): holds whoever opens the organization
 * to its security rules.
 */
class EnforceOrganizationSecurity
{
    public function __construct(private OrganizationSecurity $security) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();
        $user = Filament::auth()->user();

        abort_unless($tenant instanceof Organization && $user instanceof User, 403);

        return $this->security->enforce($user, $tenant) ?? $next($request);
    }
}
