<?php

namespace Database\Factories;

use App\Enums\ApiClientKind;
use App\Models\ApiClient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Builds API clients without usable credentials. Tests that call the API use
 * ApiClientIssuer, which returns the plain key and secret.
 *
 * @extends Factory<ApiClient>
 */
class ApiClientFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $key = 'fh_'.Str::random(40);

        return [
            'name' => fake()->company(),
            'kind' => ApiClientKind::Partner,
            'key_prefix' => substr($key, 0, 10),
            'key_hash' => ApiClient::hashKey($key),
            'require_signature' => true,
            'is_active' => true,
        ];
    }
}
