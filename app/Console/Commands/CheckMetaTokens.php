<?php

namespace App\Console\Commands;

use App\Models\MetaConnection;
use App\Services\Meta\MetaConnectionManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:meta-check-tokens')]
#[Description('Check every active Meta token (validity, expiry, permissions) and alert on problems')]
class CheckMetaTokens extends Command
{
    public function handle(MetaConnectionManager $manager): int
    {
        MetaConnection::query()->where('is_active', true)->each(function (MetaConnection $connection) use ($manager): void {
            $status = TenantContext::run($connection->organization_id, fn () => $manager->checkToken($connection));

            $this->components->twoColumnDetail($connection->name, $status->getLabel());
        });

        return self::SUCCESS;
    }
}
