<?php

namespace Database\Factories;

use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Models\MessageTemplate;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MessageTemplate>
 */
class MessageTemplateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => fake()->unique()->words(3, true),
            'channel' => MessageChannel::Email,
            'purpose' => MessagePurpose::Marketing,
            'subject' => 'Home loan rates for {{first_name}}',
            'body' => "Hello {{first_name}},\n\nOur home loan rates start at 8.4% this month.",
            'is_active' => true,
        ];
    }

    public function service(): static
    {
        return $this->state(['purpose' => MessagePurpose::Service, 'subject' => 'Your {{product}} enquiry', 'body' => 'Hello {{first_name}}, we have received your enquiry {{reference}}.']);
    }
}
