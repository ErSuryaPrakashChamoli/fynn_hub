<?php

namespace Database\Factories;

use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Models\SocialAccount;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialAccount>
 */
class SocialAccountFactory extends Factory
{
    /**
     * An Instagram profile of the default workspace, posted to by hand.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'platform' => SocialPlatform::Instagram,
            'name' => 'Acme Home Loans',
            'handle' => '@acmehomeloans',
            'publisher' => PublisherKind::Manual,
            'status' => SocialAccountStatus::Active,
        ];
    }
}
