<?php

namespace App\Services\Platform;

use App\Models\Organization;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates workspaces within plan limits and guarantees every organization
 * has exactly one default workspace.
 */
class WorkspaceManager
{
    public function __construct(private Entitlements $entitlements) {}

    public function defaultFor(Organization|int $organization): Workspace
    {
        $organizationId = $organization instanceof Organization ? $organization->getKey() : $organization;

        return TenantContext::run($organizationId, function () use ($organization, $organizationId): Workspace {
            $workspace = Workspace::query()->where('is_default', true)->first();

            if ($workspace !== null) {
                return $workspace;
            }

            $name = $organization instanceof Organization ? $organization->name : (string) Organization::query()->whereKey($organizationId)->value('name');

            return Workspace::query()->create([
                'name' => $name,
                'slug' => 'main',
                'status' => 'active',
                'is_default' => true,
            ]);
        });
    }

    /**
     * Add a client workspace within the plan's limit. The organization row
     * is locked while counting, so two workspaces created at once cannot both
     * take the last place (DEF-22).
     *
     * @param  array{name: string, legal_name?: ?string, tax_id?: ?string, billing_address?: ?string, industry?: ?string, website_url?: ?string, account_manager_user_id?: ?int, client_since?: ?string, notes?: ?string}  $attributes
     */
    public function create(Organization $organization, array $attributes): Workspace
    {
        return DB::transaction(function () use ($organization, $attributes): Workspace {
            Organization::query()->whereKey($organization->getKey())->lockForUpdate()->first();

            if (! $this->entitlements->canAddWorkspace($organization)) {
                throw ValidationException::withMessages(['name' => $this->entitlements->refusalToAdd($organization, 'Your plan does not allow more workspaces. Archive one or upgrade the plan.')]);
            }

            return TenantContext::run($organization, fn (): Workspace => Workspace::query()->create([
                ...$attributes,
                'slug' => $this->uniqueSlug($attributes['name']),
                'status' => 'active',
                'is_default' => false,
            ]));
        });
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'workspace', 50, '');
        $slug = $base;
        $suffix = 2;

        while (Workspace::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
