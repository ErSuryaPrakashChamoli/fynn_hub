<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\DomainRules;
use App\Filament\Support\RoleChoices;
use App\Models\User;
use App\Services\Platform\MembershipManager;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * Creates the account and its membership here, within the plan's seats.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $actor */
        $actor = Filament::auth()->user();

        return DomainRules::attempt(fn (): User => app(MembershipManager::class)->createMember(
            TenantContext::organization(),
            ['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']],
            UserRole::from($data['role'] instanceof UserRole ? $data['role']->value : $data['role']),
            WorkspaceAccess::from($data['workspace_access'] instanceof WorkspaceAccess ? $data['workspace_access']->value : $data['workspace_access']),
            array_map(intval(...), (array) ($data['workspaces'] ?? [])),
            (bool) ($data['is_active'] ?? true),
            $actor,
            RoleChoices::chosenCustomRole($data),
        ));
    }
}
