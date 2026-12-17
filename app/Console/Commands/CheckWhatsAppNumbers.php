<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Models\WhatsAppNumber;
use App\Services\Marketing\WhatsApp\WhatsAppNumbers;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:whatsapp-check')]
#[Description('Ask WhatsApp about every active client number: connection, quality rating and whether its token still works')]
class CheckWhatsAppNumbers extends Command
{
    public function handle(WhatsAppNumbers $numbers, Entitlements $entitlements): int
    {
        if (! $numbers->isAvailable()) {
            $this->components->info('WhatsApp is not configured (Meta app and gateway); nothing to check.');

            return self::SUCCESS;
        }

        TenantContext::each(function (Organization $organization) use ($numbers, $entitlements): void {
            if (! $entitlements->allows(Feature::MarketingAutomation, $organization)) {
                return;
            }

            WhatsAppNumber::query()->where('is_active', true)->each(function (WhatsAppNumber $number) use ($numbers, $organization): void {
                $checked = $numbers->check($number);
                $this->components->info("{$organization->name}: {$checked->label()} ".($checked->last_error ?? ($checked->connection_status ?? 'checked').', quality '.($checked->quality_rating ?? 'unknown')));
            });
        });

        return self::SUCCESS;
    }
}
