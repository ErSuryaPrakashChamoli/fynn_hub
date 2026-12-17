<?php

namespace App\Filament\Resources\Invitations\Pages;

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Invitations\InvitationResource;
use App\Filament\Support\DomainRules;
use App\Filament\Support\RoleChoices;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Platform\MembershipManager;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ManageRecords;

class ManageInvitations extends ManageRecords
{
    protected static string $resource = InvitationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Invite member')
                ->modalHeading('Invite a member')
                ->modalSubmitActionLabel('Send invitation')
                ->createAnother(false)
                ->successNotificationTitle('Invitation sent')
                ->using(function (array $data): Invitation {
                    /** @var User $actor */
                    $actor = Filament::auth()->user();

                    [$invitation] = DomainRules::attempt(fn (): array => app(MembershipManager::class)->invite(
                        TenantContext::organization(),
                        (string) $data['email'],
                        $data['role'] instanceof UserRole ? $data['role'] : UserRole::from($data['role']),
                        $data['workspace_access'] instanceof WorkspaceAccess ? $data['workspace_access'] : WorkspaceAccess::from($data['workspace_access']),
                        array_map(intval(...), (array) ($data['workspaces'] ?? [])),
                        $actor,
                        RoleChoices::chosenCustomRole($data),
                    ));

                    return $invitation;
                }),
        ];
    }
}
