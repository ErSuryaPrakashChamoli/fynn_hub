<?php

namespace Database\Factories;

use App\Enums\RequestCategory;
use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Models\ClientRequest;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientRequest>
 */
class ClientRequestFactory extends Factory
{
    /**
     * An open request of the default workspace.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'category' => RequestCategory::ChangeRequest,
            'subject' => 'Update the landing page headline',
            'description' => 'Please use the new festive offer wording.',
            'priority' => RequestPriority::Normal,
            'status' => RequestStatus::Open,
            'due_at' => now()->addDays(3),
        ];
    }
}
