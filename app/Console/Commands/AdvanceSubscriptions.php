<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Platform\SubscriptionManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('fynnhub:subscriptions')]
#[Description('Move trials and unpaid subscriptions on when their time has come, and remind owners before it')]
class AdvanceSubscriptions extends Command
{
    /**
     * One organization's failure does not keep the others waiting.
     */
    public function handle(SubscriptionManager $subscriptions): int
    {
        $failed = 0;

        TenantContext::each(function (Organization $organization) use ($subscriptions, &$failed): void {
            try {
                $before = $subscriptions->for($organization)->status;
                $after = $subscriptions->advance($organization)->status;

                if ($after !== $before) {
                    $this->components->info("{$organization->name}: {$before->getLabel()} to {$after->getLabel()}.");
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        });

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
