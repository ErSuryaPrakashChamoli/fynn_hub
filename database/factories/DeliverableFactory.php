<?php

namespace Database\Factories;

use App\Enums\DeliverableKind;
use App\Enums\DeliverableStatus;
use App\Models\Deliverable;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Deliverable>
 */
class DeliverableFactory extends Factory
{
    /**
     * A planned post of the default workspace, due at the end of this month.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'kind' => DeliverableKind::SocialPost,
            'title' => 'Festive offer post',
            'period_start' => today()->startOfMonth(),
            'due_on' => today()->endOfMonth(),
            'status' => DeliverableStatus::Planned,
        ];
    }

    public function status(DeliverableStatus $status): static
    {
        return $this->state(fn (array $attributes) => ['status' => $status]);
    }
}
