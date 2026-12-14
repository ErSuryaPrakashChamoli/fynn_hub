<?php

namespace App\Console\Commands;

use App\Models\IntegrationHealthCheck;
use App\Services\Monitoring\IntegrationMonitor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:monitor')]
#[Description('Check the health of the LMS, website, Meta and queue integrations and raise alerts')]
class MonitorIntegrations extends Command
{
    public function handle(IntegrationMonitor $monitor): int
    {
        $this->table(
            ['Integration', 'Status', 'Message'],
            collect($monitor->run())->map(fn (IntegrationHealthCheck $check): array => [
                $check->integration->getLabel(),
                $check->status->getLabel(),
                $check->message,
            ])->values()->all(),
        );

        return self::SUCCESS;
    }
}
