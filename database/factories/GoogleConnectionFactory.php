<?php

namespace Database\Factories;

use App\Models\GoogleConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoogleConnection>
 */
class GoogleConnectionFactory extends Factory
{
    /**
     * A connected Google account with access to the Data Manager API and an
     * access token valid for the next hour.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'google_subject' => (string) fake()->unique()->numberBetween(100000000000000000, 999999999999999999),
            'google_email' => fake()->unique()->userName().'@gmail.com',
            'scopes' => ['openid', 'https://www.googleapis.com/auth/userinfo.email', GoogleConnection::DataManagerScope],
            'refresh_token' => '1//0g'.fake()->regexify('[A-Za-z0-9_-]{60}'),
            'access_token' => 'ya29.'.fake()->regexify('[A-Za-z0-9_-]{80}'),
            'access_token_expires_at' => now()->addHour(),
            'is_active' => true,
        ];
    }

    /**
     * Its access token has run out, so the next call refreshes it.
     */
    public function expired(): static
    {
        return $this->state(fn (): array => ['access_token_expires_at' => now()->subMinute()]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false, 'refresh_token' => null, 'access_token' => null, 'access_token_expires_at' => null]);
    }
}
