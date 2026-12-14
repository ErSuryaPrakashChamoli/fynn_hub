<?php

namespace App\Console\Commands;

use App\Models\MetaLeadForm;
use App\Services\Meta\MetaConnectionManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:meta-backfill {form : Meta form ID} {--days=7 : How far back (Meta keeps leads 90 days)}')]
#[Description('Fetch a form\'s recent leads from Meta, for example after an outage; leads already received are skipped')]
class BackfillMetaLeads extends Command
{
    public function handle(MetaConnectionManager $manager): int
    {
        $form = MetaLeadForm::query()->where('form_id', $this->argument('form'))->first();

        if ($form === null) {
            $this->components->error('Unknown form. Run fynnhub:meta-sync-forms first.');

            return self::FAILURE;
        }

        $queued = TenantContext::run($form->organization_id, fn (): int => $manager->backfill($form, (int) $this->option('days')));

        $this->components->info("Queued {$queued} lead(s) from \"{$form->name}\" for retrieval.");

        return self::SUCCESS;
    }
}
