<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Services\Delivery\DeliveryPlanner;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:plan-deliverables {--month= : The month to plan, as YYYY-MM (default: this month)}')]
#[Description('Plan the month\'s deliverables from every active service agreement')]
class PlanDeliverables extends Command
{
    /**
     * Plans the month for every active organization whose plan includes
     * service delivery. Safe to run again: it only adds what is missing.
     */
    public function handle(DeliveryPlanner $planner, Entitlements $entitlements): int
    {
        $option = $this->option('month');

        if (filled($option) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $option) !== 1) {
            $this->components->error('Give the month as YYYY-MM.');

            return self::INVALID;
        }

        $month = filled($option) ? CarbonImmutable::createFromFormat('Y-m-d', $option.'-01')->startOfMonth() : CarbonImmutable::now()->startOfMonth();

        TenantContext::each(function (Organization $organization) use ($planner, $entitlements, $month): void {
            if (! $entitlements->allows(Feature::ServiceDelivery, $organization)) {
                return;
            }

            $created = $planner->planAll($month);

            if ($created > 0) {
                $this->components->info("{$organization->name}: {$created} deliverables planned for {$month->format('M Y')}.");
            }
        });

        return self::SUCCESS;
    }
}
