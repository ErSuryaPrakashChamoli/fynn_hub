<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Services\Finance\OverdueReminders;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:invoice-reminders')]
#[Description('Remind clients of overdue invoices, for organizations that turned reminders on')]
class SendInvoiceReminders extends Command
{
    /**
     * Runs the reminders of every active organization whose plan includes
     * invoicing; each organization's billing settings say whether to send.
     */
    public function handle(OverdueReminders $reminders, Entitlements $entitlements): int
    {
        TenantContext::each(function (Organization $organization) use ($reminders, $entitlements): void {
            if (! $entitlements->allows(Feature::Finance, $organization)) {
                return;
            }

            $sent = $reminders->run();

            if ($sent > 0) {
                $this->components->info("{$organization->name}: {$sent} overdue reminder(s) sent.");
            }
        });

        return self::SUCCESS;
    }
}
