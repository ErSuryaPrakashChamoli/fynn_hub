<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\DomainRules;
use App\Filament\Support\RoleChoices;
use App\Models\User;
use App\Services\Platform\MembershipManager;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var User $record */
        $record = $this->getRecord();
        $membership = $record->membershipIn(TenantContext::id())
            ?? $record->memberships()->where('organization_id', TenantContext::id())->first();

        return [
            ...$data,
            'role' => $membership?->role,
            'custom_role_id' => $membership?->custom_role_id,
            'is_active' => $membership?->is_active ?? false,
            'workspace_access' => $membership?->workspace_access ?? WorkspaceAccess::All,
            'workspaces' => $membership?->workspaces()->pluck('workspaces.id')->all() ?? [],
        ];
    }

    /**
     * Identity changes only for people who belong to this organization alone
     * (enforced here, not only by disabled fields); access changes go through
     * MembershipManager, which protects owners and the member's own access.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $record */
        /** @var User $actor */
        $actor = Filament::auth()->user();

        if (! UserForm::identityLocked($record)) {
            $record->update(Arr::only($data, ['name', 'email', 'password']));
        }

        $membership = $record->memberships()->where('organization_id', TenantContext::id())->firstOrFail();
        $isSelf = $record->is($actor);

        DomainRules::attempt(fn () => app(MembershipManager::class)->update(
            $membership,
            $isSelf ? $membership->role : UserRole::from($data['role'] instanceof UserRole ? $data['role']->value : $data['role']),
            $isSelf ? $membership->workspace_access : WorkspaceAccess::from($data['workspace_access'] instanceof WorkspaceAccess ? $data['workspace_access']->value : $data['workspace_access']),
            $isSelf ? array_map(intval(...), $membership->workspaces()->pluck('workspaces.id')->all()) : array_map(intval(...), (array) ($data['workspaces'] ?? [])),
            $isSelf ? $membership->is_active : (bool) ($data['is_active'] ?? false),
            $actor,
            $isSelf ? $membership->customRole : RoleChoices::chosenCustomRole($data),
        ));

        $record->forgetResolvedMemberships();

        return $record;
    }
}
