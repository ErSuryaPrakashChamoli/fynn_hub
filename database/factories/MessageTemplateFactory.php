<?php

namespace Database\Factories;

use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\WhatsAppCategory;
use App\Enums\WhatsAppParameters;
use App\Models\MessageTemplate;
use App\Models\SmsHeader;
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

    /**
     * A promotional SMS registered on DLT, as its registered text allows.
     */
    public function sms(?SmsHeader $header = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'channel' => MessageChannel::Sms,
            'subject' => null,
            'body' => 'Hi {{first_name}}, home loans from 8.4% this month. Apply: https://acme.example/offers/apply -ACME',
            'provider_template' => fake()->unique()->numerify('1107#############'),
            'sms_header_id' => $header?->getKey() ?? SmsHeader::factory(),
            'dlt_text' => 'Hi {#alphanumeric#}, home loans from {#numeric#}.4% this month. Apply: {#url#} -ACME',
        ]);
    }

    /**
     * A marketing WhatsApp template approved in English with named
     * variables.
     */
    public function whatsApp(): static
    {
        return $this->state(fn (): array => [
            'channel' => MessageChannel::WhatsApp,
            'subject' => null,
            'body' => 'Hi {{first_name}}, home loans in {{city}} from 8.4% this month.',
            'provider_template' => 'home_loan_offer',
            'whatsapp_language' => 'en',
            'whatsapp_category' => WhatsAppCategory::Marketing,
            'whatsapp_parameters' => WhatsAppParameters::Named,
        ]);
    }

    public function service(): static
    {
        return $this->state(['purpose' => MessagePurpose::Service, 'subject' => 'Your {{product}} enquiry', 'body' => 'Hello {{first_name}}, we have received your enquiry {{reference}}.']);
    }
}
