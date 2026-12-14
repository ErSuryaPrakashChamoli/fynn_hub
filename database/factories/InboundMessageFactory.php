<?php

namespace Database\Factories;

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Models\InboundMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundMessage>
 */
class InboundMessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'channel' => InboundChannel::Website,
            'method' => 'POST',
            'path' => 'api/v1/website/leads',
            'body' => '{}',
            'status' => InboundStatus::Processed,
            'received_at' => now(),
        ];
    }
}
