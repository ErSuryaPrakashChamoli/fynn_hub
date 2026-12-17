<?php

namespace Database\Factories;

use App\Models\Contact;
use App\Support\BlindIndex;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $mobile = fake()->unique()->numerify('9#########');
        $email = fake()->unique()->safeEmail();
        $index = app(BlindIndex::class);

        return [
            'name' => fake()->name(),
            'mobile' => $mobile,
            'mobile_hash' => $index->mobile($mobile),
            'mobile_last4' => substr($mobile, -4),
            'email' => $email,
            'email_hash' => $index->email($email),
        ];
    }

    /**
     * A contact with this (normalised) mobile number.
     */
    public function withMobile(string $mobile): static
    {
        return $this->state(fn (array $attributes) => [
            'mobile' => $mobile,
            'mobile_hash' => app(BlindIndex::class)->mobile($mobile),
            'mobile_last4' => substr($mobile, -4),
        ]);
    }

    /**
     * A contact with this email address.
     */
    public function withEmail(string $email): static
    {
        return $this->state(fn (array $attributes) => [
            'email' => $email,
            'email_hash' => app(BlindIndex::class)->email($email),
        ]);
    }

    /**
     * A contact known only by email.
     */
    public function withoutMobile(): static
    {
        return $this->state(fn (array $attributes) => [
            'mobile' => null,
            'mobile_hash' => null,
            'mobile_last4' => null,
        ]);
    }
}
