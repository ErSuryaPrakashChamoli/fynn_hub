<?php

namespace Database\Seeders\Demo;

use App\Enums\AdPlatform;
use App\Enums\ApiClientKind;
use App\Enums\ConversionPlatform;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Enums\MetaConnectionStatus;
use App\Models\AdPlatformConnection;
use App\Models\ConversionDestination;
use App\Models\GoogleConnection;
use App\Models\IntegrationConnection;
use App\Models\LeadSource;
use App\Models\LmsEmployee;
use App\Models\LoanProduct;
use App\Models\MetaConnection;
use App\Models\MetaLeadForm;
use App\Models\MetaPage;
use App\Models\WhatsAppNumber;
use App\Services\Security\ApiClientIssuer;
use Database\Seeders\LmsStatusMappingSeeder;
use Database\Seeders\LoanProductSeeder;

/**
 * Integrations and Configuration: the simulated LMS with its sales team,
 * API keys, and switched-off examples of the accounts to connect. The
 * examples hold no working token and are never called.
 */
class IntegrationSeeder extends DemoModuleSeeder
{
    private const string NotARealToken = 'sample-not-a-real-token';

    /**
     * LMS employee ID => [name, designation, team].
     *
     * @var array<string, array{string, string, string}>
     */
    private const array SalesTeam = [
        'E101' => ['Amit Pawar', 'Relationship manager', 'Mumbai'],
        'E102' => ['Sneha Patil', 'Relationship manager', 'Mumbai'],
        'E103' => ['Faisal Ansari', 'Senior relationship manager', 'Mumbai'],
        'E201' => ['Kavya Reddy', 'Relationship manager', 'Pune'],
        'E202' => ['Manoj Yadav', 'Relationship manager', 'Pune'],
        'E203' => ['Divya Shah', 'Senior relationship manager', 'Pune'],
    ];

    public function guide(): array
    {
        return [
            'Integrations → Connections' => 'A simulated LMS that answers like the real one, so leads can be sent and assigned',
            'Integrations → API Clients' => 'Keys for the website and a partner (rotate one to see a new key)',
            'Integrations → Meta connections, Meta lead forms, Google accounts, Ad platform accounts' => 'Switched-off examples: connect the real accounts here',
            'Marketing → WhatsApp numbers, Conversion destinations' => 'Switched-off examples of a WhatsApp number, and of sending results back to Google Analytics',
            'Configuration → Loan Products, LMS status mapping' => 'The loan catalogue and what each LMS status means',
        ];
    }

    public function run(): void
    {
        $this->call([LoanProductSeeder::class, LmsStatusMappingSeeder::class]);

        $this->lms();
        $this->apiClients();
        $this->examples();
    }

    private function lms(): void
    {
        IntegrationConnection::query()->create([
            'type' => IntegrationType::Lms,
            'provider' => IntegrationProvider::Simulated,
            'name' => 'Simulated LMS',
            'is_enabled' => true,
            'settings' => ['simulation' => [
                'max_active_leads' => 80,
                'daily_limit' => 40,
                'teams' => array_map(fn (array $person): string => $person[2], self::SalesTeam),
            ]],
            'created_by' => $this->member('integrations')->getKey(),
        ]);

        $this->at($this->daysAgo(88), function (): void {
            foreach (self::SalesTeam as $id => [$name, $designation, $team]) {
                LmsEmployee::query()->create(['lms_scope' => 0, 'lms_employee_id' => $id, 'name' => $name, 'designation' => $designation, 'team' => $team, 'last_seen_at' => now()]);
            }
        });
    }

    private function apiClients(): void
    {
        $issuer = app(ApiClientIssuer::class);
        $by = $this->member('integrations');
        $source = fn (string $code): LeadSource => LeadSource::query()->where('code', $code)->firstOrFail();

        $issuer->issue('Sunrise website', ApiClientKind::Website, $source(LeadSource::Website), createdBy: $by, workspace: $this->client(self::LendingClient));
        $issuer->issue('PropertyHub partner', ApiClientKind::Partner, $source(LeadSource::PartnerApi), createdBy: $by);
        $issuer->issue('Simulated LMS events', ApiClientKind::Lms, createdBy: $by);
    }

    private function examples(): void
    {
        $by = $this->member('integrations')->getKey();

        $meta = MetaConnection::query()->create([
            'name' => 'Example: Sunrise on Meta (switched off)',
            'business_id' => '100000000000001',
            'access_token' => self::NotARealToken,
            'token_type' => 'system_user',
            'status' => MetaConnectionStatus::Active,
            'is_active' => false,
            'created_by' => $by,
        ]);
        $page = MetaPage::query()->create([
            'workspace_id' => $this->client(self::LendingClient)->getKey(),
            'meta_connection_id' => $meta->getKey(),
            'page_id' => '100000000000002',
            'name' => 'Sunrise Home Loans',
            'instagram_username' => 'sunrisehomeloans.example',
            'is_active' => false,
        ]);
        MetaLeadForm::query()->create([
            'meta_page_id' => $page->getKey(),
            'form_id' => '100000000000003',
            'name' => 'Home loan enquiry form',
            'status' => 'ACTIVE',
            'locale' => 'en_GB',
            'questions' => [['key' => 'full_name', 'label' => 'Full name'], ['key' => 'phone_number', 'label' => 'Phone number'], ['key' => 'city', 'label' => 'City']],
            'loan_product_id' => LoanProduct::query()->where('code', 'home_loan')->value('id'),
            'is_active' => false,
        ]);

        GoogleConnection::query()->create([
            'google_subject' => 'demo-google-account',
            'google_email' => self::email('google'),
            'scopes' => ['openid'],
            'is_active' => false,
            'last_error' => 'Example only: connect a real Google account.',
            'connected_by_user_id' => $by,
        ]);

        AdPlatformConnection::query()->create([
            'platform' => AdPlatform::LinkedIn,
            'external_user' => 'urn:li:person:demo',
            'name' => 'Example LinkedIn member',
            'scopes' => ['r_ads'],
            'is_active' => false,
            'last_error' => 'Example only: connect a real LinkedIn member.',
            'connected_by_user_id' => $by,
        ]);

        WhatsAppNumber::query()->create([
            'workspace_id' => $this->client(self::LendingClient)->getKey(),
            'phone_number_id' => '100000000000004',
            'business_account_id' => '100000000000005',
            'display_phone_number' => '+91 90000 00000',
            'verified_name' => 'Sunrise Home Loans (example)',
            'access_token' => self::NotARealToken,
            'is_active' => false,
            'created_by_user_id' => $by,
        ]);

        ConversionDestination::query()->create([
            'workspace_id' => $this->client(self::LendingClient)->getKey(),
            'platform' => ConversionPlatform::Ga4,
            'account_id' => 'G-0000000000',
            'secret' => self::NotARealToken,
            'stages' => ConversionPlatform::Ga4->defaultStages(),
            'send_values' => false,
            'is_active' => false,
            'created_by_user_id' => $by,
        ]);
    }
}
