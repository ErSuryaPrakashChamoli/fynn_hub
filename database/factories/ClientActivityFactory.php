<?php

namespace Database\Factories;

use App\Enums\ClientActivityType;
use App\Models\ClientActivity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientActivity>
 */
class ClientActivityFactory extends Factory
{
    /**
     * An activity; give it a workspace or a prospect.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => ClientActivityType::Call,
            'subject' => 'Discovery call',
            'occurred_at' => now(),
        ];
    }
}
