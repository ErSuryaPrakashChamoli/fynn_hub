<?php

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesOrganization;
use App\Enums\ApiClientKind;
use App\Models\LeadSource;
use App\Services\Security\ApiClientIssuer;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:api-client {name} {kind : website, lms, partner or google_ads} {--source= : Lead source code (partner keys need one)} {--unsigned : Allow requests without an HMAC signature} {--ip=* : Allowed IP addresses or CIDR ranges} {--organization= : Organization slug (needed when there are several)}')]
#[Description('Issue an API key and signing secret for the website, the LMS, a partner or Google Ads lead forms (shown once)')]
class IssueApiClient extends Command
{
    use ResolvesOrganization;

    public function handle(ApiClientIssuer $issuer): int
    {
        $kind = ApiClientKind::tryFrom((string) $this->argument('kind'));

        if ($kind === null) {
            $this->components->error('Kind must be website, lms, partner or google_ads.');

            return self::FAILURE;
        }

        return TenantContext::run($this->organization(), fn (): int => $this->issue($issuer, $kind));
    }

    private function issue(ApiClientIssuer $issuer, ApiClientKind $kind): int
    {
        $source = $this->option('source') === null ? null : LeadSource::findByCode((string) $this->option('source'));

        if ($this->option('source') !== null && $source === null) {
            $this->components->error('Unknown lead source code.');

            return self::FAILURE;
        }

        if ($kind === ApiClientKind::Website) {
            $source ??= LeadSource::findByCode(LeadSource::Website);
        }

        if ($kind->needsSource() && $source === null) {
            $this->components->error('A '.$kind->getLabel().' key needs --source.');

            return self::FAILURE;
        }

        $credentials = $issuer->issue((string) $this->argument('name'), $kind, $source, ! $this->option('unsigned'), (array) $this->option('ip'));

        $this->components->warn('Copy these now. FLI stores only a hash of the key and will not show either again.');
        if ($kind === ApiClientKind::GoogleAds) {
            $this->components->twoColumnDetail('Webhook URL', route('webhooks.google-ads.receive'));
            $this->components->twoColumnDetail('Key', (string) $credentials->plainKey);

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('API key', (string) $credentials->plainKey);
        $this->components->twoColumnDetail('Signing secret', (string) $credentials->plainSecret);

        return self::SUCCESS;
    }
}
