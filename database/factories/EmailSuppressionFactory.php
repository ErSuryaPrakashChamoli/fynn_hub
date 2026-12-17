<?php

namespace Database\Factories;

use App\Enums\SuppressionReason;
use App\Models\EmailSuppression;
use App\Support\BlindIndex;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailSuppression>
 */
class EmailSuppressionFactory extends Factory
{
    /**
     * An address that bounced yesterday.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $email = fake()->unique()->safeEmail();

        return [
            'email_hash' => app(BlindIndex::class)->email($email),
            'masked_email' => mb_substr($email, 0, 1).'***@'.explode('@', $email)[1],
            'reason' => SuppressionReason::HardBounce,
            'source' => 'import',
            'suppressed_at' => now()->subDay(),
        ];
    }

    /**
     * Suppressing the given address.
     */
    public function forEmail(string $email): static
    {
        return $this->state(fn (): array => [
            'email_hash' => app(BlindIndex::class)->email($email),
            'masked_email' => mb_substr($email, 0, 1).'***@'.explode('@', $email)[1],
        ]);
    }
}
