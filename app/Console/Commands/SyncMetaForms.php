<?php

namespace App\Console\Commands;

use App\Models\MetaPage;
use App\Services\Meta\MetaConnectionManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('fynnhub:meta-sync-forms {--page= : Only this Facebook Page ID}')]
#[Description('Discover the Instant Forms of connected Facebook Pages')]
class SyncMetaForms extends Command
{
    public function handle(MetaConnectionManager $manager): int
    {
        $failed = false;

        MetaPage::query()
            ->where('is_active', true)
            ->when($this->option('page'), fn ($query, $page) => $query->where('page_id', $page))
            ->each(function (MetaPage $page) use ($manager, &$failed): void {
                try {
                    $this->components->twoColumnDetail($page->name, TenantContext::run($page->organization_id, fn (): int => $manager->syncForms($page)).' form(s)');
                } catch (Throwable $exception) {
                    $failed = true;
                    $this->components->error($page->name.': '.$exception->getMessage());
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
