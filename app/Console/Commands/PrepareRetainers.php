<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Models\Membership;
use App\Models\Organization;
use App\Services\Finance\Invoicing;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:prepare-retainers {--month= : The month to invoice, as YYYY-MM (default: this month)}')]
#[Description('Draft the month\'s retainer invoices from every active service agreement')]
class PrepareRetainers extends Command
{
    /**
     * Drafts the month's retainer invoices for every active organization
     * whose plan includes invoicing, and tells its finance managers. Safe to
     * run again: an agreement gets one invoice per month. Drafts are never
     * issued or sent here: finance checks and issues them.
     */
    public function handle(Invoicing $invoicing, Entitlements $entitlements): int
    {
        $option = $this->option('month');

        if (filled($option) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $option) !== 1) {
            $this->components->error('Give the month as YYYY-MM.');

            return self::INVALID;
        }

        TenantContext::each(function (Organization $organization) use ($invoicing, $entitlements, $option): void {
            if (! $entitlements->allows(Feature::Finance, $organization)) {
                return;
            }

            $month = filled($option)
                ? CarbonImmutable::createFromFormat('Y-m-d', $option.'-01', TenantContext::timezone())->startOfMonth()
                : CarbonImmutable::now(TenantContext::timezone())->startOfMonth();
            $created = $invoicing->prepareRetainers($month);

            if ($created === 0) {
                return;
            }

            $this->components->info("{$organization->name}: {$created} retainer invoice(s) drafted for {$month->format('M Y')}.");
            $this->tellFinance($organization, $created, $month);
        });

        return self::SUCCESS;
    }

    private function tellFinance(Organization $organization, int $created, CarbonImmutable $month): void
    {
        $recipients = Membership::query()
            ->where('organization_id', $organization->getKey())
            ->where('is_active', true)
            ->with(['user', 'customRole'])
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->grants(Permission::ManageFinance) && $membership->user?->is_active !== false)
            ->map(fn (Membership $membership) => $membership->user)
            ->filter()
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::make()
            ->title(($created === 1 ? '1 retainer invoice' : "{$created} retainer invoices").' drafted for '.$month->format('F Y'))
            ->body('Check and issue them.')
            ->icon('heroicon-o-document-currency-rupee')
            ->actions([
                Action::make('open')->label('Open invoices')->url(route('filament.admin.resources.invoices.index', ['tenant' => $organization->slug]))->markAsRead(),
            ])
            ->sendToDatabase($recipients->all());
    }
}
