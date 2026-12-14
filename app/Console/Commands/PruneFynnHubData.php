<?php

namespace App\Console\Commands;

use App\Enums\AlertStatus;
use App\Enums\InboundStatus;
use App\Models\Alert;
use App\Models\HttpCallLog;
use App\Models\InboundMessage;
use App\Models\IntegrationHealthCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:prune')]
#[Description('Apply FynnHub retention: drop old inbound request bodies, HTTP call logs, health checks and resolved alerts')]
class PruneFynnHubData extends Command
{
    public function handle(): int
    {
        $bodies = InboundMessage::query()
            ->whereNull('body_pruned_at')
            ->whereIn('status', [InboundStatus::Processed, InboundStatus::Rejected])
            ->where('received_at', '<', now()->subDays((int) config('fynnhub.retention.inbound_message_body_days')))
            ->update(['body' => null, 'headers' => null, 'body_pruned_at' => now()]);

        $logDays = (int) config('fynnhub.monitoring.http_log_retention_days');
        $logs = HttpCallLog::query()->where('created_at', '<', now()->subDays($logDays))->delete();
        $checks = IntegrationHealthCheck::query()->where('checked_at', '<', now()->subDays($logDays))->delete();
        $alerts = Alert::query()
            ->where('status', AlertStatus::Resolved)
            ->where('resolved_at', '<', now()->subDays((int) config('fynnhub.retention.resolved_alert_days')))
            ->delete();

        $this->components->info("Pruned {$bodies} request body(ies), {$logs} HTTP log(s), {$checks} health check(s), {$alerts} resolved alert(s).");

        return self::SUCCESS;
    }
}
