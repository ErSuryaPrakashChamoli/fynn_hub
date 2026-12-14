<?php

namespace Database\Factories;

use App\Enums\AccountAccess;
use App\Enums\AccountPlatform;
use App\Models\ClientAccount;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientAccount>
 */
class ClientAccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'platform' => AccountPlatform::Website,
            'name' => 'Main website',
            'url' => 'https://www.example.com',
            'access_status' => AccountAccess::Granted,
            'owned_by' => 'client',
        ];
    }
}
