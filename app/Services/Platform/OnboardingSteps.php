<?php

namespace App\Services\Platform;

use App\Enums\Plan;
use App\Filament\Pages\ManageSubscription;
use App\Filament\Pages\Tenancy\EditOrganizationProfile;
use App\Filament\Resources\ApiClients\ApiClientResource;
use App\Filament\Resources\Invitations\InvitationResource;
use App\Filament\Resources\Workspaces\WorkspaceResource;
use App\Models\ApiClient;
use App\Models\Lead;
use App\Models\MetaConnection;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use Filament\Facades\Filament;

/**
 * What a new organization still has to set up. Each step is read from what
 * exists, so a step done anywhere in FLI counts.
 */
class OnboardingSteps
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * @return list<array{title: string, detail: string, url: ?string, done: bool}>
     */
    public function for(Organization $organization, User $user): array
    {
        $steps = [
            ['title' => 'Say where alerts go', 'detail' => 'Set the alert email, your holidays and how leads are reviewed.', 'url' => EditOrganizationProfile::getUrl(), 'done' => filled($organization->settings['alert_email'] ?? null)],
            ['title' => 'Protect your account', 'detail' => 'Turn on two-factor authentication in your profile.', 'url' => Filament::getProfileUrl(), 'done' => filled($user->getAppAuthenticationSecret())],
            ['title' => 'Invite your team', 'detail' => 'Each person gets their own account and role.', 'url' => InvitationResource::getUrl(), 'done' => $this->entitlements->seatsUsed($organization) > 1],
            ['title' => 'Connect where leads come from', 'detail' => 'Create a key for your website or a partner, or connect Meta.', 'url' => ApiClientResource::getUrl(), 'done' => ApiClient::query()->exists() || MetaConnection::query()->exists() || Lead::query()->exists()],
            ['title' => 'Choose a plan', 'detail' => 'The trial ends by itself; a plan keeps everything running.', 'url' => ManageSubscription::getUrl(), 'done' => $organization->plan !== Plan::Trial],
        ];

        if ($organization->isAgency()) {
            array_splice($steps, 2, 0, [['title' => 'Add your first client', 'detail' => 'Each client has its own workspace. The trial has room for one: rename the first one to your client.', 'url' => WorkspaceResource::getUrl(), 'done' => Workspace::query()->count() > 1 || Workspace::query()->value('name') !== $organization->name]]);
        }

        return $steps;
    }
}
