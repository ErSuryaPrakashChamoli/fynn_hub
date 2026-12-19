<?php

namespace App\Console\Commands;

use App\Enums\AlertStatus;
use App\Enums\InboundStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\Alert;
use App\Models\ErrorGroup;
use App\Models\HttpCallLog;
use App\Models\InboundMessage;
use App\Models\IntegrationHealthCheck;
use App\Models\Signup;
use App\Models\SubscriptionPayment;
use App\Models\WebsiteEvent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:prune')]
#[Description('Apply FynnHub retention: drop old inbound request bodies, HTTP call logs, health checks, resolved alerts, old errors, unconfirmed signups and website events')]
class PruneFynnHubData extends Command
{
    /**
     * Retention applies to every organization at once, whatever tenant the
     * process happens to be working as.
     */
    public function handle(): int
    {
        $bodies = InboundMessage::query()
            ->withoutGlobalScopes()
            ->whereNull('body_pruned_at')
            ->whereIn('status', [InboundStatus::Processed, InboundStatus::Rejected])
            ->where('received_at', '<', now()->subDays((int) config('fynnhub.retention.inbound_message_body_days')))
            ->update(['body' => null, 'headers' => null, 'body_pruned_at' => now()]);

        $logDays = (int) config('fynnhub.monitoring.http_log_retention_days');
        $logs = HttpCallLog::query()->withoutGlobalScopes()->where('created_at', '<', now()->subDays($logDays))->delete();
        $checks = IntegrationHealthCheck::query()->withoutGlobalScopes()->where('checked_at', '<', now()->subDays($logDays))->delete();
        $alerts = Alert::query()
            ->withoutGlobalScopes()
            ->where('status', AlertStatus::Resolved)
            ->where('resolved_at', '<', now()->subDays((int) config('fynnhub.retention.resolved_alert_days')))
            ->delete();

        $signups = Signup::query()->whereNull('completed_at')->where('expires_at', '<', now()->subDays((int) config('fynnhub.retention.unconfirmed_signup_days')))->delete();

        $errors = ErrorGroup::query()->where('last_seen_at', '<', now()->subDays((int) config('fynnhub.retention.error_group_days')))->delete();

        $payments = SubscriptionPayment::query()->where('status', SubscriptionPaymentStatus::Closed)->where('updated_at', '<', now()->subDays((int) config('fynnhub.retention.unpaid_payment_days')))->delete();

        $events = 0;
        $cutoff = now()->subDays((int) config('fynnhub.retention.website_event_days'));

        do {
            $deleted = WebsiteEvent::query()->withoutGlobalScopes()->where('occurred_at', '<', $cutoff)->limit(5000)->delete();
            $events += $deleted;
        } while ($deleted === 5000);

        $this->components->info("Pruned {$bodies} request body(ies), {$logs} HTTP log(s), {$checks} health check(s), {$alerts} resolved alert(s), {$signups} unconfirmed signup(s), {$events} website event(s).");
        $this->components->info("Pruned {$errors} error(s) not seen for a long time and {$payments} payment page(s) nobody paid on.");

        return self::SUCCESS;
    }
}
