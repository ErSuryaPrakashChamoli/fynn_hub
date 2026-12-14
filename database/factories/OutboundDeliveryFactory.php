<?php

namespace Database\Factories;

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Models\Lead;
use App\Models\OutboundDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OutboundDelivery>
 */
class OutboundDeliveryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'target' => DeliveryTarget::Lms,
            'lead_id' => Lead::factory(),
            'event' => 'lead.create',
            'idempotency_key' => 'fynnhub:'.Str::ulid().':lead.create',
            'payload' => ['data' => []],
            'status' => DeliveryStatus::Pending,
        ];
    }
}
