<?php

namespace App\Console\Commands;

use App\Models\GoogleConnection;
use App\Models\Organization;
use App\Services\Google\GoogleConnections;
use App\Services\Google\GoogleOAuth;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:google-check')]
#[Description('Renew the access of every connected Google account, so one Google stopped accepting is flagged before conversions wait on it')]
class CheckGoogleConnections extends Command
{
    public function handle(GoogleConnections $connections, GoogleOAuth $oauth): int
    {
        if (! $oauth->isConfigured()) {
            $this->components->info('Google sign-in is not configured; nothing to check.');

            return self::SUCCESS;
        }

        TenantContext::each(function (Organization $organization) use ($connections): void {
            GoogleConnection::query()->where('is_active', true)->each(function (GoogleConnection $connection) use ($connections, $organization): void {
                $problem = $connections->check($connection);
                $this->components->info("{$organization->name}: {$connection->label()} ".($problem ?? 'accepted'));
            });
        });

        return self::SUCCESS;
    }
}
