<?php

namespace Database\Seeders;

use App\Enums\OperatingMode;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Services\Platform\OrganizationProvisioner;
use App\Support\Tenancy\TenantContext;
use Closure;
use Database\Seeders\Demo\AdvertisingSeeder;
use Database\Seeders\Demo\ClientSeeder;
use Database\Seeders\Demo\ContentSeeder;
use Database\Seeders\Demo\CreatorSeeder;
use Database\Seeders\Demo\DeliverySeeder;
use Database\Seeders\Demo\DemoModuleSeeder;
use Database\Seeders\Demo\FinanceSeeder;
use Database\Seeders\Demo\IntegrationSeeder;
use Database\Seeders\Demo\LeadSeeder;
use Database\Seeders\Demo\MessagingSeeder;
use Database\Seeders\Demo\MonitoringSeeder;
use Database\Seeders\Demo\ReportSeeder;
use Database\Seeders\Demo\ReputationSeeder;
use Database\Seeders\Demo\SeoSeeder;
use Database\Seeders\Demo\ServiceCatalogueSeeder;
use Database\Seeders\Demo\TeamSeeder;
use Database\Seeders\Demo\WebsiteSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A sample agency with every module set up and two months of work in it, to
 * see how FLI is set up and used:
 *
 *     php artisan db:seed --class=DemoSeeder
 *
 * It is an organization of its own, so the real one is left alone. Nothing
 * leaves the server while it is made: emails are dropped and calls to other
 * services refused. Connections to Meta, Google and others are there as
 * switched-off examples. It never runs in production.
 */
class DemoSeeder extends Seeder
{
    public const string Slug = 'demo-agency';

    /**
     * In order: later modules use what earlier ones made.
     *
     * @var list<class-string<DemoModuleSeeder>>
     */
    public const array Modules = [
        TeamSeeder::class,
        ServiceCatalogueSeeder::class,
        ClientSeeder::class,
        IntegrationSeeder::class,
        WebsiteSeeder::class,
        AdvertisingSeeder::class,
        LeadSeeder::class,
        SeoSeeder::class,
        ContentSeeder::class,
        CreatorSeeder::class,
        MessagingSeeder::class,
        ReputationSeeder::class,
        DeliverySeeder::class,
        FinanceSeeder::class,
        ReportSeeder::class,
        MonitoringSeeder::class,
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('The demo organization is not for production. Run it on a local or staging copy (APP_ENV other than production).');

            return;
        }

        $existing = Organization::query()->where('slug', self::Slug)->first();

        if ($existing !== null) {
            isset($existing->settings['demo_ready_at'])
                ? $this->command?->info('The demo organization is already there; nothing was changed.')
                : $this->command?->error('An earlier run stopped part way. Start again on an empty database: php artisan migrate:fresh --seed, then this seeder.');

            return;
        }

        $password = $this->password();

        $organization = $this->keepingEverythingHere(function () use ($password): Organization {
            $organization = $this->organization($password);

            TenantContext::run($organization, function (): void {
                foreach (self::Modules as $module) {
                    $this->call($module);
                }
            });

            return $organization;
        });

        $organization->refresh();
        $organization->update(['settings' => [...$organization->settings, 'demo_ready_at' => now()->toIso8601String()]]);
        $this->explain($organization, $password);
    }

    /**
     * The agency, its owner, and the platform's administrators as owners
     * too, so they find it in their organization menu.
     */
    private function organization(string $password): Organization
    {
        $owner = User::query()->create([
            'name' => 'Riya Malhotra',
            'email' => DemoModuleSeeder::email('owner'),
            'password' => $password,
            'is_active' => true,
        ]);
        $owner->forceFill(['email_verified_at' => now()])->save();

        $organization = Carbon::withTestNow(now()->subDays(90), fn (): Organization => app(OrganizationProvisioner::class)->provision([
            'name' => 'Brightwave Digital (demo)',
            'slug' => self::Slug,
            'operating_mode' => OperatingMode::Agency,
            'plan' => Plan::Agency,
        ], $owner));

        foreach (User::query()->where('is_platform_admin', true)->get() as $administrator) {
            Membership::query()->create([
                'organization_id' => $organization->getKey(),
                'user_id' => $administrator->getKey(),
                'role' => UserRole::Owner,
                'workspace_access' => WorkspaceAccess::All,
                'is_active' => true,
                'joined_at' => now(),
            ]);
        }

        // Administration → Organization settings, and Finance → Billing settings.
        $organization->update(['settings' => [
            'alert_email' => DemoModuleSeeder::email('alerts'),
            'currency' => 'INR',
            'working_hours' => ['days' => [1, 2, 3, 4, 5, 6], 'from' => '09:30', 'to' => '18:30'],
            'holidays' => [now()->addYear()->format('Y').'-01-26', now()->addYear()->format('Y').'-08-15', now()->addYear()->format('Y').'-10-02'],
            'review' => ['quality_below' => 25, 'data_problems' => true],
            'billing' => [
                'legal_name' => 'Brightwave Digital Pvt Ltd (sample)',
                'address' => "4th Floor, Sample Towers\nBaner Road, Pune 411045",
                'tax_mode' => 'gst',
                'tax_id' => '27AAAAA0000A1Z2',
                'state_code' => '27',
                'default_tax_rate' => 18,
                'default_sac_code' => '998361',
                'invoice_prefix' => 'BW',
                'credit_note_prefix' => 'BWCN',
                'payment_terms_days' => 15,
                'payment_instructions' => 'Sample only. Put your bank account or UPI ID here.',
                'currency' => 'INR',
                'overdue_reminders' => false,
            ],
        ]]);

        return $organization;
    }

    /**
     * Run jobs at once, drop emails and refuse calls to other services
     * while the demo is made.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    private function keepingEverythingHere(Closure $work): mixed
    {
        $previous = ['queue.default' => config('queue.default'), 'mail.default' => config('mail.default')];
        $refusedBefore = Http::preventingStrayRequests();

        config(['queue.default' => 'sync', 'mail.default' => 'array']);
        Http::preventStrayRequests();

        try {
            return $work();
        } finally {
            config($previous);
            Http::preventStrayRequests($refusedBefore);
            Carbon::setTestNow();
        }
    }

    /**
     * FLI_DEMO_PASSWORD; without it "password" on a developer's computer
     * and a random one anywhere else.
     */
    private function password(): string
    {
        $configured = config('fynnhub.demo.password');

        return match (true) {
            filled($configured) => (string) $configured,
            app()->environment('local', 'testing') => 'password',
            default => Str::password(16, symbols: false),
        };
    }

    private function explain(Organization $organization, string $password): void
    {
        if ($this->command === null) {
            return;
        }

        $this->command->newLine();
        $this->command->info("{$organization->name} is ready. Sign in at ".url('/admin/'.self::Slug).' with the password '.$password);
        $this->command->table(['Sign in as', 'Who they are', 'What they see'], [
            [DemoModuleSeeder::email('owner'), 'Agency owner', 'Everything'],
            [DemoModuleSeeder::email('manager'), 'Account manager', 'Clients, delivery, content, marketing'],
            [DemoModuleSeeder::email('operations'), 'Operations', 'Leads, review, distribution'],
            [DemoModuleSeeder::email('writer'), 'Content writer (own role)', 'Content and time'],
            [DemoModuleSeeder::email('client.sunrise'), 'A client', 'The client portal'],
        ]);

        $this->command->table(['In the menu', 'What the demo shows'], collect(self::Modules)
            ->flatMap(fn (string $module): array => app($module)->guide())
            ->map(fn (string $shows, string $menu): array => [$menu, $shows])
            ->values()
            ->all());
    }
}
