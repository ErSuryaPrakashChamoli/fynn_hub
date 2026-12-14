<?php

namespace App\Console\Commands;

use App\Models\MetaPage;
use App\Services\Meta\MetaConnectionManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:meta-subscribe {page : Facebook Page ID}')]
#[Description('Subscribe the FynnHub Meta app to a Page\'s leadgen webhook')]
class SubscribeMetaPage extends Command
{
    public function handle(MetaConnectionManager $manager): int
    {
        $page = MetaPage::query()->where('page_id', $this->argument('page'))->first();

        if ($page === null) {
            $this->components->error('Unknown Page. Add the Meta connection and discover its Pages first.');

            return self::FAILURE;
        }

        TenantContext::run($page->organization_id, fn () => $manager->subscribe($page));

        $this->components->info("Subscribed to leadgen events for \"{$page->name}\".");

        return self::SUCCESS;
    }
}
