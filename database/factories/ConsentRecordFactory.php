<?php

namespace Database\Factories;

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Models\ConsentRecord;
use App\Models\Contact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConsentRecord>
 */
class ConsentRecordFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'purpose' => ConsentPurpose::LeadContact,
            'channel' => ConsentChannel::Any,
            'status' => ConsentStatus::Granted,
            'source' => ConsentSource::PartnerApi,
            'wording' => 'I agree to be contacted about my loan enquiry.',
            'captured_at' => now(),
        ];
    }

    public function withdrawn(): static
    {
        return $this->state(fn (array $attributes) => ['status' => ConsentStatus::Withdrawn, 'source' => ConsentSource::Operator]);
    }
}
