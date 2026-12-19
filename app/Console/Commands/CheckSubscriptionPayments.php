<?php

namespace App\Console\Commands;

use App\Services\Payments\SubscriptionPayments;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:subscription-payments')]
#[Description('Ask the payment provider about open payment pages, and invoice payments that have no invoice yet')]
class CheckSubscriptionPayments extends Command
{
    public function handle(SubscriptionPayments $payments): int
    {
        ['settled' => $settled, 'failed' => $failed] = $payments->catchUp();
        $this->components->info("{$settled} payment page(s) settled, {$failed} failure(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
