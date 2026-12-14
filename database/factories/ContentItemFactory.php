<?php

namespace Database\Factories;

use App\Enums\ContentFormat;
use App\Enums\ContentPlatform;
use App\Enums\ContentStage;
use App\Models\ContentItem;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContentItem>
 */
class ContentItemFactory extends Factory
{
    /**
     * A briefed Instagram post of the default workspace, planned for the
     * end of this month and needing the client's approval.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'title' => 'Home loan rate drop post',
            'format' => ContentFormat::Post,
            'stage' => ContentStage::Briefed,
            'brief' => 'Announce the lower home loan rate.',
            'platforms' => [ContentPlatform::Instagram->value],
            'planned_publish_on' => today()->endOfMonth(),
            'requires_client_approval' => true,
        ];
    }

    public function stage(ContentStage $stage): static
    {
        return $this->state(fn (array $attributes) => ['stage' => $stage]);
    }
}
