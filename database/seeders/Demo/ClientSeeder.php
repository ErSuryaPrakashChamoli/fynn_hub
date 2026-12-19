<?php

namespace Database\Seeders\Demo;

use App\Enums\AccountAccess;
use App\Enums\AccountPlatform;
use App\Enums\ChargeFrequency;
use App\Enums\ClientActivityType;
use App\Enums\ClientDocumentStatus;
use App\Enums\ClientDocumentType;
use App\Enums\ProspectLostReason;
use App\Enums\ProspectSource;
use App\Enums\ProspectStage;
use App\Enums\RequestCategory;
use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\ServiceCategory;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\Brand;
use App\Models\ClientAccount;
use App\Models\ClientActivity;
use App\Models\ClientContact;
use App\Models\ClientDocument;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Models\Service;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientOnboarding;
use App\Services\Clients\ClientRequestDesk;
use App\Services\Clients\ProposalManager;
use App\Services\Clients\ProspectPipeline;
use App\Services\Platform\MembershipManager;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Clients: two running clients, one just won through a proposal, the sales
 * pipeline, client requests, and the clients' own portal users.
 */
class ClientSeeder extends DemoModuleSeeder
{
    public function guide(): array
    {
        return [
            'Clients → Clients' => 'Sunrise Home Loans (leads and ads), GreenLeaf Organics (content and creators), UrbanNest Interiors (just won, being onboarded)',
            'Clients → Prospects, Proposals' => 'A prospect in every stage; a draft, a sent and an accepted proposal',
            'Clients → Requests' => 'Requests from clients: new, in progress, waiting, resolved',
        ];
    }

    public function run(): void
    {
        $lending = $this->lendingClient();
        $retail = $this->retailClient();
        $new = $this->wonClient();

        $this->portalUsers($lending, $retail, $new);
        $this->requests($lending, $retail);
        $this->prospects();
    }

    private function lendingClient(): Workspace
    {
        $client = $this->addClient([
            'name' => 'Sunrise Home Loans',
            'legal_name' => 'Sunrise Housing Finance Pvt Ltd (sample)',
            'tax_id' => '27BBBBB0000B1ZT',
            'billing_address' => "Sample Plaza, MG Road\nMumbai 400001",
            'industry' => 'Lending',
            'website_url' => 'https://www.sunrise.example',
            'notes' => 'Leads come from the website, Meta and Google, and go to the (simulated) LMS.',
        ], clientForDays: 85);

        $this->contact($client, 'Anita Desai', 'Head of Marketing', 'client.sunrise', '9000000001', isPrimary: true);
        $this->contact($client, 'Rahul Verma', 'Finance Manager', 'finance.sunrise', '9000000002');
        $this->brand($client, 'Sunrise', 'Your home, sooner', 'Plain, warm and exact about numbers. No jargon, no pressure.', ['#E07A1F', '#1F3A5F']);
        $this->accounts($client, [
            [AccountPlatform::Website, 'Main website', 'https://www.sunrise.example', AccountAccess::Granted],
            [AccountPlatform::MetaAds, 'Meta ad account', 'https://business.facebook.com', AccountAccess::Granted],
            [AccountPlatform::GoogleAds, 'Google Ads', 'https://ads.google.com', AccountAccess::Granted],
            [AccountPlatform::SearchConsole, 'Search Console', null, AccountAccess::Requested],
        ]);
        $this->document($client, ClientDocumentType::Contract, 'Retainer agreement', ClientDocumentStatus::Signed, effectiveDaysAgo: 85, expiresInDays: 25, value: 900000);
        $this->document($client, ClientDocumentType::Nda, 'Mutual NDA', ClientDocumentStatus::Signed, effectiveDaysAgo: 85, expiresInDays: 640);
        $this->finishOnboarding($client);

        return $client;
    }

    private function retailClient(): Workspace
    {
        $client = $this->addClient([
            'name' => 'GreenLeaf Organics',
            'legal_name' => 'GreenLeaf Foods LLP (sample)',
            'tax_id' => '29CCCCC0000C1ZG',
            'billing_address' => "Sample Arcade, 100 Feet Road\nBengaluru 560038",
            'industry' => 'Food and wellness',
            'website_url' => 'https://www.greenleaf.example',
            'notes' => 'Social media, creators and reviews. Every post needs the client\'s approval.',
        ], clientForDays: 70);

        $this->contact($client, 'Farah Khan', 'Founder', 'client.greenleaf', '9000000003', isPrimary: true);
        $this->brand($client, 'GreenLeaf', 'Good food, honestly grown', 'Friendly and curious. Short sentences. Never make health claims.', ['#3A7D44', '#F4E9CD']);
        $this->accounts($client, [
            [AccountPlatform::Instagram, 'Instagram', 'https://www.instagram.com', AccountAccess::Granted],
            [AccountPlatform::YouTube, 'YouTube channel', 'https://www.youtube.com', AccountAccess::Requested],
        ]);
        $this->document($client, ClientDocumentType::BrandGuidelines, 'Brand guidelines', ClientDocumentStatus::Signed, effectiveDaysAgo: 70, shared: true);
        $this->finishOnboarding($client);

        return $client;
    }

    /**
     * Prospect → proposal → accepted → client, agreements and first invoice.
     */
    private function wonClient(): Workspace
    {
        $owner = $this->member('owner');
        $manager = $this->member('manager');
        $proposals = app(ProposalManager::class);
        $pipeline = app(ProspectPipeline::class);

        $prospect = $this->at($this->daysAgo(45), fn (): Prospect => $this->prospect('UrbanNest Interiors', 'Nikhil Batra', ProspectStage::New, 62000, ProspectSource::Website, 'Interior design'));

        $this->at($this->daysAgo(44), fn () => $this->activity(null, $prospect, ClientActivityType::Call, 'Discovery call', 'Wants a new website and enquiries from Pune and Mumbai.'));
        $this->at($this->daysAgo(42), fn () => $pipeline->moveTo($prospect, ProspectStage::Qualified, $manager));

        $proposal = $this->at($this->daysAgo(40), function () use ($prospect, $manager, $proposals): Proposal {
            $proposal = $this->proposal($prospect, 'Website and lead generation', 'UrbanNest gets a new website in six weeks, then a steady flow of enquiries.', [
                [ServiceCategory::WebsiteMaintenance, 'Website care', ChargeFrequency::Monthly, 12000],
                [ServiceCategory::LeadGeneration, 'Lead generation', ChargeFrequency::Monthly, 50000],
                [null, 'Website design and build', ChargeFrequency::OneTime, 180000],
            ]);

            return $proposals->send($proposal, self::email('client.urbannest'), $manager);
        });

        $this->at($this->daysAgo(34), fn (): Proposal => $proposals->accept($proposal, 'Nikhil Batra', $manager));

        $client = $this->at($this->daysAgo(33), fn (): Workspace => $pipeline->win($prospect->refresh(), $manager, [
            'legal_name' => 'UrbanNest Interiors Pvt Ltd (sample)',
            'industry' => 'Interior design',
            'website_url' => 'https://www.urbannest.example',
            'account_manager_user_id' => $manager->getKey(),
        ]));
        $client->forceFill(['tax_id' => '27DDDDD0000D1ZB', 'billing_address' => "Sample Square, FC Road\nPune 411004"])->save();

        $this->at($this->daysAgo(32), fn (): array => $proposals->setUp($proposal->refresh(), $owner));

        $onboarding = app(ClientOnboarding::class);

        foreach ($client->onboardingTasks()->orderBy('sort_order')->limit(3)->get() as $index => $task) {
            $this->at($this->daysAgo(30 - $index * 3), fn () => $onboarding->complete($task, $manager));
        }

        return $client;
    }

    private function portalUsers(Workspace $lending, Workspace $retail, Workspace $new): void
    {
        $members = app(MembershipManager::class);
        $owner = $this->member('owner');

        foreach ([
            ['client.sunrise', 'Anita Desai', $lending],
            ['client.greenleaf', 'Farah Khan', $retail],
            ['client.urbannest', 'Nikhil Batra', $new],
        ] as [$key, $name, $client]) {
            $members->createMember(
                TenantContext::organization(),
                ['name' => $name, 'email' => self::email($key), 'password' => $owner->password],
                UserRole::Client,
                WorkspaceAccess::Selected,
                [$client->getKey()],
                true,
                $owner,
            )->forceFill(['email_verified_at' => now()])->save();
        }
    }

    private function requests(Workspace $lending, Workspace $retail): void
    {
        $desk = app(ClientRequestDesk::class);
        $manager = $this->member('manager');
        $anita = $this->member('client.sunrise');
        $farah = $this->member('client.greenleaf');

        $raise = fn (int $daysAgo, Workspace $client, User $by, RequestCategory $category, string $subject, string $text, RequestPriority $priority = RequestPriority::Normal) => $this->at(
            $this->daysAgo($daysAgo, '10:15'),
            fn () => $desk->raise($client, ['category' => $category, 'subject' => $subject, 'description' => $text, 'priority' => $priority], $by),
        );

        $resolved = $raise(20, $lending, $anita, RequestCategory::ChangeRequest, 'Change the rate on the landing page', 'Our home loan rate is now 8.35%. Please update the page and the ads.', RequestPriority::High);
        $this->at($this->daysAgo(20, '12:40'), fn () => $desk->comment($resolved, $manager, 'On it. The page changes today and the ads tomorrow morning.'));
        $this->at($this->daysAgo(19, '11:30'), fn () => $desk->changeStatus($resolved, RequestStatus::Resolved, $manager, 'The page and all four ads show 8.35%.'));

        $waiting = $raise(6, $retail, $farah, RequestCategory::NewRequirement, 'Posts for the millet range', 'We launch three millet snacks next month and need posts for them.');
        $this->at($this->daysAgo(5, '10:00'), fn () => $desk->changeStatus($waiting, RequestStatus::WaitingOnClient, $manager, 'Please send the pack photos and the launch date.'));

        $inProgress = $raise(3, $lending, $anita, RequestCategory::Issue, 'Two leads arrived without a phone number', 'Both came from the website form yesterday evening.', RequestPriority::High);
        $this->at($this->daysAgo(3, '11:05'), fn () => $desk->comment($inProgress, $manager, 'Checking the form now.'));
        $this->at($this->daysAgo(3, '11:10'), fn () => $desk->comment($inProgress, $manager, 'The old form lets people skip the number. Dev is fixing it.', internal: true));
        $this->at($this->daysAgo(3, '11:12'), fn () => $desk->changeStatus($inProgress, RequestStatus::InProgress, $manager));

        $raise(1, $retail, $farah, RequestCategory::Question, 'Which posts did best last month?', 'We want to plan the next shoot around them.', RequestPriority::Low);
    }

    private function prospects(): void
    {
        $manager = $this->member('manager');
        $pipeline = app(ProspectPipeline::class);

        $this->at($this->daysAgo(1), fn () => $this->prospect('Peak Fitness Studios', 'Aditi Rao', ProspectStage::New, 30000, ProspectSource::SocialMedia, 'Fitness', followUpInDays: 2));

        $contacted = $this->at($this->daysAgo(9), fn () => $this->prospect('BlueWave Travels', 'Sameer Joshi', ProspectStage::New, 45000, ProspectSource::Referral, 'Travel', followUpInDays: 1));
        $this->at($this->daysAgo(8), fn () => $this->activity(null, $contacted, ClientActivityType::Call, 'Intro call', 'Interested in paid ads before the summer season.', followUpInDays: 10));
        $this->at($this->daysAgo(8, '12:00'), fn () => $pipeline->moveTo($contacted, ProspectStage::Contacted, $manager));

        $qualified = $this->at($this->daysAgo(18), fn () => $this->prospect('Ivy League Coaching', 'Pooja Menon', ProspectStage::New, 55000, ProspectSource::Website, 'Education', followUpInDays: 3));
        $this->at($this->daysAgo(15), fn () => $pipeline->moveTo($qualified, ProspectStage::Qualified, $manager));
        $this->at($this->daysAgo(2), fn () => $this->proposal($qualified, 'Admissions season campaign', 'A three-month campaign for the admissions season.', [
            [ServiceCategory::PaidAdvertising, 'Paid advertising', ChargeFrequency::Monthly, 35000],
            [null, 'Landing page', ChargeFrequency::OneTime, 25000],
        ]));

        $sent = $this->at($this->daysAgo(25), fn () => $this->prospect('Northstar Clinics', 'Dr Kabir Sethi', ProspectStage::New, 80000, ProspectSource::Event, 'Healthcare', followUpInDays: 4));
        $this->at($this->daysAgo(7), function () use ($sent, $manager): void {
            $proposal = $this->proposal($sent, 'Reputation and SEO retainer', 'More good reviews, quicker replies and local search visibility.', [
                [ServiceCategory::ReputationManagement, 'Reputation management', ChargeFrequency::Monthly, 15000],
                [ServiceCategory::Seo, 'Local SEO', ChargeFrequency::Monthly, 30000],
            ]);
            app(ProposalManager::class)->send($proposal, self::email('northstar'), $manager);
        });

        $negotiating = $this->at($this->daysAgo(30), fn () => $this->prospect('Harvest Table Restaurants', 'Leena Thomas', ProspectStage::New, 70000, ProspectSource::Partner, 'Restaurants', followUpInDays: 1));
        $this->at($this->daysAgo(12), fn () => $pipeline->moveTo($negotiating, ProspectStage::Negotiation, $manager));

        $lost = $this->at($this->daysAgo(50), fn () => $this->prospect('Metro Electronics', 'Varun Gill', ProspectStage::New, 60000, ProspectSource::Outbound, 'Retail'));
        $this->at($this->daysAgo(28), fn () => $pipeline->lose($lost, $manager, ProspectLostReason::Price, 'Chose a cheaper freelancer. Try again after the festive season.'));
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function addClient(array $details, int $clientForDays): Workspace
    {
        return $this->at($this->daysAgo($clientForDays), fn (): Workspace => app(WorkspaceManager::class)->create(TenantContext::organization(), [
            ...$details,
            'account_manager_user_id' => $this->member('manager')->getKey(),
            'client_since' => $this->date(0),
        ]));
    }

    private function contact(Workspace $client, string $name, string $designation, string $key, string $phone, bool $isPrimary = false): void
    {
        ClientContact::query()->create([
            'workspace_id' => $client->getKey(),
            'name' => $name,
            'designation' => $designation,
            'email' => self::email($key),
            'phone' => $phone,
            'is_primary' => $isPrimary,
            'receives_reports' => $isPrimary,
        ]);
    }

    /**
     * @param  list<string>  $colors
     */
    private function brand(Workspace $client, string $name, string $tagline, string $tone, array $colors): void
    {
        Brand::query()->create([
            'workspace_id' => $client->getKey(),
            'name' => $name,
            'tagline' => $tagline,
            'tone_of_voice' => $tone,
            'colors' => $colors,
            'fonts' => ['Inter', 'Georgia'],
            'guidelines' => 'Keep clear space around the logo. Use the first colour for buttons and headings.',
        ]);
    }

    /**
     * @param  list<array{AccountPlatform, string, ?string, AccountAccess}>  $accounts
     */
    private function accounts(Workspace $client, array $accounts): void
    {
        foreach ($accounts as [$platform, $name, $url, $access]) {
            ClientAccount::query()->create([
                'workspace_id' => $client->getKey(),
                'platform' => $platform,
                'name' => $name,
                'url' => $url,
                'access_status' => $access,
                'owned_by' => 'client',
                'access_verified_at' => $access === AccountAccess::Granted ? now()->subDays(60) : null,
            ]);
        }
    }

    private function document(Workspace $client, ClientDocumentType $type, string $title, ClientDocumentStatus $status, int $effectiveDaysAgo, ?int $expiresInDays = null, ?int $value = null, bool $shared = false): void
    {
        $disk = (string) config('fynnhub.clients.documents_disk');
        $path = 'client-documents/demo/'.$client->slug.'/'.str($title)->slug().'.pdf';
        $file = $this->storePdf($disk, $path, [$title, $client->name, '', 'Sample document made by the demo seeder.', 'Upload the real one under the client\'s Documents.']);

        $document = ClientDocument::query()->create([
            'workspace_id' => $client->getKey(),
            'type' => $type,
            'title' => $title,
            'status' => $status,
            'disk' => $disk,
            'path' => $path,
            'file_name' => basename($path),
            'mime_type' => 'application/pdf',
            ...$file,
            'shared_with_client' => $shared,
            'effective_on' => $this->date($effectiveDaysAgo),
            'expires_on' => $expiresInDays === null ? null : $this->date(-$expiresInDays),
            'renewal_notice_days' => $expiresInDays === null ? null : 30,
            'value' => $value,
            'currency' => 'INR',
            'uploaded_by_user_id' => $this->member('manager')->getKey(),
        ]);
        $this->markAsSampleFile($document);
    }

    private function finishOnboarding(Workspace $client): void
    {
        $onboarding = app(ClientOnboarding::class);
        $onboarding->start($client);

        $this->at($this->daysAgo(60), fn () => $client->onboardingTasks()->orderBy('sort_order')->get()
            ->each(fn ($task) => $onboarding->complete($task, $this->member('manager'))));
    }

    private function prospect(string $company, string $contact, ProspectStage $stage, int $monthlyValue, ProspectSource $source, string $industry, ?int $followUpInDays = null): Prospect
    {
        return Prospect::query()->create([
            'company_name' => $company,
            'contact_name' => $contact,
            'contact_designation' => 'Owner',
            'contact_email' => self::email(str($company)->slug('.')->toString()),
            'contact_phone' => '900000'.str_pad((string) (crc32($company) % 10000), 4, '0', STR_PAD_LEFT),
            'industry' => $industry,
            'source' => $source,
            'stage' => $stage,
            'estimated_monthly_value' => $monthlyValue,
            'owner_user_id' => $this->member('manager')->getKey(),
            'next_follow_up_at' => $followUpInDays === null ? null : CarbonImmutable::parse($this->date(-$followUpInDays).' 11:00'),
            'stage_changed_at' => now(),
        ]);
    }

    /**
     * @param  list<array{?ServiceCategory, string, ChargeFrequency, int}>  $lines
     */
    private function proposal(Prospect $prospect, string $title, string $introduction, array $lines): Proposal
    {
        $proposal = Proposal::query()->create([
            'prospect_id' => $prospect->getKey(),
            'title' => $title,
            'currency' => 'INR',
            'valid_until' => now()->addDays(30)->toDateString(),
            'introduction' => $introduction,
            'terms' => "Fees are before GST.\nEither side can end a monthly service with 30 days' notice.",
            'created_by_user_id' => $this->member('manager')->getKey(),
        ]);

        foreach ($lines as $index => [$category, $description, $frequency, $price]) {
            $proposal->lines()->create([
                'position' => $index + 1,
                'service_id' => $category === null ? null : Service::query()->where('category', $category)->firstOrFail()->getKey(),
                'description' => $description,
                'frequency' => $frequency,
                'quantity' => 1,
                'unit_price' => $price,
            ]);
        }

        return app(ProposalManager::class)->recalculate($proposal->refresh());
    }

    private function activity(?Workspace $client, ?Prospect $prospect, ClientActivityType $type, string $subject, string $body, ?int $followUpInDays = null): void
    {
        ClientActivity::query()->create([
            'workspace_id' => $client?->getKey(),
            'prospect_id' => $prospect?->getKey(),
            'type' => $type,
            'subject' => $subject,
            'body' => $body,
            'occurred_at' => now(),
            'user_id' => $this->member('manager')->getKey(),
            'follow_up_on' => $followUpInDays === null ? null : $this->date(-$followUpInDays),
        ]);
    }
}
