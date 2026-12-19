<?php

namespace App\Services\Payments;

/**
 * A payment page the provider opened.
 */
final readonly class PaymentPage
{
    public function __construct(public string $id, public string $url) {}
}
