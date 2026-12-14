<?php

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesOrganization;
use App\Enums\ApiClientKind;
use App\Models\LeadSource;
use App\Services\Simulation\LocalApiSimulator;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('fynnhub:simulate-website-lead {--source=enquiry : Website form type} {--mobile= : Mobile number (random if omitted)} {--product=personal-loan : Website product slug} {--organization= : Organization slug (needed when there are several)}')]
#[Description('SIMULATION: post a FynnOn v1 lead to FynnHub exactly as the website would (not available in production)')]
class SimulateWebsiteLead extends Command
{
    use ResolvesOrganization;

    public function handle(LocalApiSimulator $simulator): int
    {
        if (app()->isProduction()) {
            $this->components->error('Simulations are disabled in production.');

            return self::FAILURE;
        }

        $formType = (string) $this->option('source');
        $reference = 'fynnedge:'.$formType.':SIM-'.Str::upper(Str::random(10));
        $payload = [
            'schema_version' => '1',
            'event' => 'lead.created',
            'reference' => $reference,
            'source' => $formType,
            'source_label' => Str::headline($formType),
            'submitted_at' => now()->toIso8601String(),
            'sent_at' => now()->toIso8601String(),
            'contact' => [
                'name' => fake()->name(),
                'mobile' => $this->option('mobile') ?: fake()->numerify('9#########'),
                'email' => fake()->safeEmail(),
                'mobile_verified' => true,
                'mobile_verified_at' => now()->toIso8601String(),
            ],
            'loan' => ['product' => Str::headline((string) $this->option('product')), 'product_slug' => $this->option('product'), 'amount' => fake()->numberBetween(1, 50) * 100000],
            'form' => ['type' => $formType, 'placement' => 'Simulator', 'channel' => 'website', 'message' => null],
            'attribution' => ['page_url' => 'https://www.fynnedge.com/simulated', 'page_path' => '/simulated', 'referrer' => null, 'utm_source' => 'simulator', 'utm_medium' => null, 'utm_campaign' => null, 'utm_term' => null, 'utm_content' => null],
            'status' => 'new',
        ];

        $result = TenantContext::run($this->organization(), fn (): array => $simulator->asTemporaryClient(ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website), fn ($credentials) => $simulator->send(
            $credentials,
            'POST',
            '/api/v1/website/leads',
            $payload,
            ['Idempotency-Key' => $reference.':lead.created', 'X-FynnEdge-Event' => 'lead.created'],
        )));

        $this->components->warn('SIMULATION: this lead did not come from the website.');
        $this->line('HTTP '.$result['status']);
        $this->line((string) json_encode($result['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $result['status'] < 300 ? self::SUCCESS : self::FAILURE;
    }
}
