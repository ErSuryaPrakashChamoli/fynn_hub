<?php

namespace Database\Seeders\Demo;

use App\Enums\ExperimentStatus;
use App\Enums\SnippetInstallStatus;
use App\Enums\WebsiteEventType;
use App\Models\UtmLink;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Models\WebsiteExperiment;
use App\Models\WebsiteExperimentExposure;
use App\Models\WebsiteFunnel;
use App\Services\Website\WebsiteExperiments;
use App\Support\Tenancy\TenantContext;

/**
 * Marketing → Websites: a month of visits as the snippet on the client's
 * site would report them, a funnel, a running headline test, and tracked
 * links.
 */
class WebsiteSeeder extends DemoModuleSeeder
{
    private const int Days = 30;

    /**
     * Where a visit came from: [share in %, utm source, medium, campaign, referrer].
     *
     * @var list<array{int, ?string, ?string, ?string, ?string}>
     */
    private const array Traffic = [
        [34, 'google', 'cpc', 'home-loan-search', 'www.google.com'],
        [24, 'facebook', 'paid_social', 'festive-home-loans', 'www.facebook.com'],
        [22, null, null, null, 'www.google.com'],
        [12, null, null, null, null],
        [8, 'newsletter', 'email', 'december-offer', null],
    ];

    public function guide(): array
    {
        return [
            'Marketing → Websites' => 'The snippet to install, a 4-step funnel and a running A/B test on the headline',
            'Marketing → Website analytics' => '30 days of visits, sources, pages and form drop-off',
            'Marketing → Campaign links' => 'Tracked links for Google, Facebook and email',
        ];
    }

    public function run(): void
    {
        mt_srand(2026);

        $client = $this->client(self::LendingClient);
        $by = $this->member('marketing');

        $website = Website::query()->create([
            'workspace_id' => $client->getKey(),
            'name' => 'Sunrise website',
            'domain' => 'www.sunrise.example',
            'site_key' => Website::newSiteKey(),
            'is_active' => true,
            'install_status' => SnippetInstallStatus::Installed,
            'install_detail' => 'Sample: press "Check installation" on a real site.',
            'install_checked_at' => now(),
            'created_by_user_id' => $by->getKey(),
        ]);

        WebsiteFunnel::query()->create([
            'website_id' => $website->getKey(),
            'name' => 'Home loan enquiry',
            'steps' => [
                ['label' => 'Saw the home loan page', 'event' => WebsiteEventType::PageView->value, 'value' => '/home-loan'],
                ['label' => 'Clicked "Check eligibility"', 'event' => WebsiteEventType::CtaClick->value, 'value' => 'check-eligibility'],
                ['label' => 'Started the form', 'event' => WebsiteEventType::FormStart->value, 'value' => 'home-loan-enquiry'],
                ['label' => 'Sent the form', 'event' => WebsiteEventType::FormSubmit->value, 'value' => 'home-loan-enquiry'],
            ],
        ]);

        $experiment = WebsiteExperiment::query()->create([
            'website_id' => $website->getKey(),
            'key' => 'hero-headline',
            'name' => 'Headline on the home loan page',
            'status' => ExperimentStatus::Draft,
            'variants' => [
                ['key' => 'a', 'label' => 'Home loans from 8.35%', 'weight' => 50],
                ['key' => 'b', 'label' => 'Own your home sooner', 'weight' => 50],
            ],
            'goal_event' => WebsiteEventType::FormSubmit,
            'goal_value' => 'home-loan-enquiry',
            'created_by_user_id' => $by->getKey(),
        ]);
        $this->at($this->daysAgo(self::Days), fn () => app(WebsiteExperiments::class)->start($experiment, $by));

        $this->visits($website, $experiment);

        foreach ([
            ['Google search ads', 'google', 'cpc', 'home-loan-search'],
            ['Facebook festive ads', 'facebook', 'paid_social', 'festive-home-loans'],
            ['December newsletter', 'newsletter', 'email', 'december-offer'],
        ] as [$name, $source, $medium, $campaign]) {
            $base = 'https://www.sunrise.example/home-loan';
            UtmLink::query()->create([
                'workspace_id' => $client->getKey(),
                'name' => $name,
                'base_url' => $base,
                'utm_source' => $source,
                'utm_medium' => $medium,
                'utm_campaign' => $campaign,
                'url' => UtmLink::build($base, ['utm_source' => $source, 'utm_medium' => $medium, 'utm_campaign' => $campaign]),
                'created_by_user_id' => $by->getKey(),
            ]);
        }
    }

    private function visits(Website $website, WebsiteExperiment $experiment): void
    {
        $events = [];
        $exposures = [];
        $latest = null;

        for ($daysAgo = self::Days - 1; $daysAgo >= 1; $daysAgo--) {
            for ($visit = mt_rand(18, 32); $visit > 0; $visit--) {
                $at = $this->daysAgo($daysAgo, sprintf('%02d:%02d', mt_rand(8, 22), mt_rand(0, 59)));
                $visitor = 'v'.bin2hex(pack('N3', mt_rand(), mt_rand(), mt_rand()));
                [, $source, $medium, $campaign, $referrer] = $this->trafficSource();
                $variant = mt_rand(0, 1) === 0 ? 'a' : 'b';
                $steps = $this->steps($variant);
                $base = [
                    'organization_id' => TenantContext::id(),
                    'website_id' => $website->getKey(),
                    'visitor_id' => $visitor,
                    'session_id' => 's'.substr($visitor, 1),
                    'form_key' => null,
                    'label' => null,
                    'utm_source' => $source,
                    'utm_medium' => $medium,
                    'utm_campaign' => $campaign,
                    'referrer_host' => $referrer,
                    'device' => mt_rand(1, 100) <= 72 ? WebsiteEvent::DeviceMobile : WebsiteEvent::DeviceDesktop,
                    'experiment_key' => null,
                    'variant_key' => null,
                ];

                foreach ($steps as $index => $step) {
                    $moment = $at->addSeconds($index * mt_rand(15, 50));
                    $latest = $latest === null || $moment->gt($latest) ? $moment : $latest;
                    $events[] = [...$base, ...$step, 'occurred_at' => $moment->format('Y-m-d H:i:s.u')];

                    if ($step['event'] === WebsiteEventType::ExperimentView->value) {
                        $exposures[] = [
                            'organization_id' => TenantContext::id(),
                            'website_experiment_id' => $experiment->getKey(),
                            'visitor_id' => $visitor,
                            'variant_key' => $variant,
                            'first_seen_at' => $moment->format('Y-m-d H:i:s.u'),
                        ];
                    }
                }
            }
        }

        foreach (array_chunk($events, 400) as $rows) {
            WebsiteEvent::query()->insert($rows);
        }

        foreach (array_chunk($exposures, 400) as $rows) {
            WebsiteExperimentExposure::query()->insert($rows);
        }

        $website->forceFill(['last_event_at' => $latest])->save();
    }

    /**
     * @return array{int, ?string, ?string, ?string, ?string}
     */
    private function trafficSource(): array
    {
        $point = mt_rand(1, 100);

        foreach (self::Traffic as $source) {
            $point -= $source[0];

            if ($point <= 0) {
                return $source;
            }
        }

        return self::Traffic[0];
    }

    /**
     * What one visitor did, going on to each next step less often.
     *
     * @return list<array<string, ?string>>
     */
    private function steps(string $variant): array
    {
        $landsOnHomeLoans = mt_rand(1, 100) <= 70;
        $path = $landsOnHomeLoans ? '/home-loan' : ['/', '/personal-loan', '/blog/first-home-checklist', '/about'][mt_rand(0, 3)];
        $steps = [['event' => WebsiteEventType::PageView->value, 'path' => $path]];

        if (! $landsOnHomeLoans) {
            return $steps;
        }

        $steps[] = ['event' => WebsiteEventType::ExperimentView->value, 'path' => $path, 'experiment_key' => 'hero-headline', 'variant_key' => $variant];

        if (mt_rand(1, 100) > 46) {
            return $steps;
        }

        $steps[] = ['event' => WebsiteEventType::CtaClick->value, 'path' => $path, 'label' => 'check-eligibility'];

        if (mt_rand(1, 100) > 62) {
            return $steps;
        }

        $steps[] = ['event' => WebsiteEventType::FormStart->value, 'path' => $path, 'form_key' => 'home-loan-enquiry'];
        $finishes = mt_rand(1, 100) <= ($variant === 'b' ? 58 : 38);
        $steps[] = [
            'event' => ($finishes ? WebsiteEventType::FormSubmit : WebsiteEventType::FormAbandon)->value,
            'path' => $path,
            'form_key' => 'home-loan-enquiry',
            'label' => $finishes ? null : 'monthly_income',
        ];

        return $steps;
    }
}
