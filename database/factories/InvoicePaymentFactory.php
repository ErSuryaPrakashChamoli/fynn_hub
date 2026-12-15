<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Models\InvoicePayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvoicePayment>
 */
class InvoicePaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'amount' => 1000,
            'received_on' => today(),
            'method' => PaymentMethod::BankTransfer,
        ];
    }
}
