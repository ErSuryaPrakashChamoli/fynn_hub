<?php

namespace Database\Seeders\Demo;

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\DistributionStatus;
use App\Enums\DistributionStrategy;
use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\RejectionReason;
use App\Enums\SourceDriver;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Consent\ConsentStatement;
use App\Services\Distribution\PolicyManager;
use App\Services\Distribution\PoolClaimService;
use App\Services\Imports\LeadImportManager;
use App\Services\Imports\OutcomeImportManager;
use App\Services\Intake\IncomingLead;
use App\Services\Intake\LeadIntake;
use App\Services\Leads\LeadReviewer;
use App\Services\Leads\SalesOutcomeRecorder;
use App\Services\Lms\LmsEventProcessor;
use App\Services\Outbound\OutboundDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * Leads: two months of enquiries through the same intake, review,
 * distribution and LMS steps a real lead takes, plus spreadsheet imports
 * and progress recorded by hand.
 */
class LeadSeeder extends DemoModuleSeeder
{
    /**
     * Source code of UrbanNest's enquiries, which no LMS receives.
     */
    public const string InteriorSource = 'urbannest_website';

    private const string ReviewedSource = 'property_fair';

    private const int Days = 60;

    private const string ContactWording = 'I agree to be contacted about my loan enquiry by call, SMS, WhatsApp or email.';

    private const string MarketingWording = 'Send me offers and news by email, SMS and WhatsApp.';

    /**
     * @var list<string>
     */
    private const array FirstNames = ['Aarav', 'Diya', 'Vihaan', 'Ananya', 'Rohan', 'Isha', 'Karan', 'Meera', 'Nikhil', 'Pooja', 'Rahul', 'Simran', 'Tarun', 'Ishita', 'Yash', 'Zara', 'Imran', 'Lakshmi', 'Joseph', 'Gurpreet'];

    /**
     * @var list<string>
     */
    private const array LastNames = ['Sharma', 'Patel', 'Iyer', 'Khan', 'Singh', 'Nair', 'Das', 'Reddy', 'Joshi', 'Mehta', 'Fernandes', 'Kulkarni', 'Bose', 'Gupta', 'Pillai'];

    /**
     * @var list<array{string, string, string}>
     */
    private const array Cities = [['Mumbai', 'Maharashtra', '400001'], ['Pune', 'Maharashtra', '411001'], ['Thane', 'Maharashtra', '400601'], ['Nashik', 'Maharashtra', '422001'], ['Navi Mumbai', 'Maharashtra', '400703']];

    /**
     * Loan product => [share in %, smallest amount, largest amount].
     *
     * @var array<string, array{int, int, int}>
     */
    private const array Products = [
        'home_loan' => [58, 2_500_000, 9_000_000],
        'lap' => [14, 1_500_000, 6_000_000],
        'personal_loan' => [20, 100_000, 800_000],
        'business_loan' => [8, 500_000, 3_000_000],
    ];

    private int $sequence = 0;

    /**
     * @var array<string, LeadSource>
     */
    private array $sources = [];

    public function guide(): array
    {
        return [
            'Leads → Leads' => 'About 150 leads from the website, Meta, Google, a partner, imports and referrals, at every step from new to disbursed',
            'Leads → Review queue' => 'Leads from a property fair waiting for a person to approve or reject them',
            'Leads → Lead pool' => 'Direct enquiries waiting for the first relationship manager to claim them',
            'Leads → Imports, Outcome imports' => 'A lead spreadsheet with two bad rows, and an outcome file',
            'Leads → Distribution policies' => 'Four rules for who gets a lead: best performers, open pool, first come, and after hours (switched off)',
            'Configuration → Lead Sources' => 'How each source behaves: one that is reviewed first, one that no LMS receives',
            'Reports → Reports, Lead quality, Lead routing, Attribution' => 'Two months of figures from these leads',
        ];
    }

    public function run(): void
    {
        mt_srand(4242);

        $this->sources();
        $this->policies();
        $this->twoMonthsOfLeads();
        $this->specialCases();
        $this->reviewQueue();
        $this->openPool();
        $this->interiorLeads();
        $this->imports();
    }

    private function sources(): void
    {
        LeadSource::query()->create([
            'code' => self::ReviewedSource,
            'name' => 'Property fair desk',
            'channel' => LeadChannel::Referral,
            'driver' => SourceDriver::ManualEntry,
            'is_active' => true,
            'distribute_to_lms' => true,
            'settings' => ['review_new_leads' => true],
            'description' => 'Sample: every lead from this source waits for a person to check it.',
        ]);
        LeadSource::query()->create([
            'code' => self::InteriorSource,
            'name' => 'UrbanNest website',
            'channel' => LeadChannel::Website,
            'driver' => SourceDriver::ManualEntry,
            'is_active' => true,
            'distribute_to_lms' => false,
            'description' => 'Sample: not sent to an LMS; the team records progress on each lead.',
        ]);

        $this->sources = LeadSource::query()->get()->keyBy('code')->all();
    }

    private function policies(): void
    {
        $policies = app(PolicyManager::class);
        $by = $this->member('operations');

        $this->at($this->daysAgo(self::Days + 1), function () use ($policies, $by): void {
            $policies->save(null, [
                'name' => 'After hours: duty pool',
                'description' => 'Example, switched off. Leads arriving outside working hours wait in a pool for the duty team, and go to the normal policy when the office opens.',
                'priority' => 10,
                'is_active' => false,
                'strategy' => DistributionStrategy::OddHourPool->value,
                'fallback_strategy' => DistributionStrategy::Fcfs->value,
                'settings' => ['claim_window_minutes' => 30, 'max_pending_claims' => 3],
                'conditions' => ['schedule' => ['hours' => 'outside']],
            ], $by);
            $policies->save(null, [
                'name' => 'Home loans: best performers first',
                'description' => 'Home loan and property leads go more often to the people who convert and have room.',
                'priority' => 20,
                'is_active' => true,
                'strategy' => DistributionStrategy::Weighted->value,
                'fallback_strategy' => DistributionStrategy::Fcfs->value,
                'settings' => ['weights' => ['conversion_rate' => 40, 'approval_rate' => 25, 'capacity_headroom' => 35]],
                'conditions' => ['product_ids' => LoanProduct::query()->whereIn('code', ['home_loan', 'lap'])->pluck('id')->all(), 'source_codes' => [LeadSource::Website, LeadSource::Facebook, LeadSource::Instagram, LeadSource::PartnerApi, 'referral']],
            ], $by);
            $policies->save(null, [
                'name' => 'Direct enquiries: open pool',
                'description' => 'Walk-ins and phone enquiries: the first person to claim one gets it.',
                'priority' => 30,
                'is_active' => true,
                'strategy' => DistributionStrategy::OpenPool->value,
                'fallback_strategy' => DistributionStrategy::Fcfs->value,
                'settings' => ['claim_window_minutes' => 1440, 'daily_claim_limit' => 10, 'max_pending_claims' => 3],
                'conditions' => ['source_codes' => [LeadSource::Direct]],
            ], $by);
            $policies->save(null, [
                'name' => 'Everything else: first come, first served',
                'description' => 'The catch-all: whoever has waited longest gets the next lead.',
                'priority' => 100,
                'is_active' => true,
                'strategy' => DistributionStrategy::Fcfs->value,
                'fallback_strategy' => DistributionStrategy::LmsDirect->value,
                'settings' => [],
                'conditions' => [],
            ], $by);
        });
    }

    private function twoMonthsOfLeads(): void
    {
        $client = $this->client(self::LendingClient);

        for ($daysAgo = self::Days; $daysAgo >= 1; $daysAgo--) {
            $times = array_map(fn (): string => sprintf('%02d:%02d', mt_rand(9, 18), mt_rand(0, 59)), range(1, mt_rand(1, 3)));
            sort($times);

            foreach ($times as $time) {
                $receivedAt = $this->daysAgo($daysAgo, $time);
                $lead = $this->capture($this->channel(), $client, $receivedAt);
                $this->progress($lead, $receivedAt);
            }
        }
    }

    /**
     * Where the next lead comes from: [source code, form, attribution].
     *
     * @return array{string, ?string, array<string, mixed>}
     */
    private function channel(): array
    {
        $site = ['page_url' => 'https://www.sunrise.example/home-loan', 'page_path' => '/home-loan'];
        $meta = fn (string $platform, string $id): array => [
            'platform' => $platform,
            'campaign_id' => $id,
            'campaign_name' => AdvertisingSeeder::Accounts['meta'][2][$id][0],
            'adset_name' => 'Mumbai and Pune, 28–50',
            'ad_name' => mt_rand(0, 1) === 0 ? 'Family at the door' : 'EMI calculator',
        ];

        return match (true) {
            ($point = mt_rand(1, 100)) <= 28 => [LeadSource::Facebook, null, $meta('facebook', '120210000001')],
            $point <= 42 => [LeadSource::Instagram, null, $meta('instagram', '120210000002')],
            $point <= 68 => [LeadSource::Website, 'enquiry', [...$site, 'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'home-loan-search', 'campaign_id' => '22000000001', 'campaign_name' => 'home-loan-search']],
            $point <= 84 => [LeadSource::Website, 'online_application', [...$site, 'referrer' => 'https://www.google.com/']],
            $point <= 93 => [LeadSource::PartnerApi, null, ['utm_source' => 'propertyhub', 'utm_medium' => 'partner']],
            default => ['referral', null, []],
        };
    }

    /**
     * @param  array{string, ?string, array<string, mixed>}  $channel
     */
    private function capture(array $channel, ?Workspace $client, CarbonImmutable $receivedAt, ?string $mobile = null, ?string $name = null, ?string $product = null, bool $mayContact = true): Lead
    {
        [$source, $form, $attribution] = $channel;
        $number = ++$this->sequence;
        $name ??= self::FirstNames[($number * 7) % count(self::FirstNames)].' '.self::LastNames[($number * 4) % count(self::LastNames)];
        $mobile ??= '90000'.str_pad((string) (10000 + $number), 5, '0', STR_PAD_LEFT);
        $product ??= $this->product();
        [, $least, $most] = self::Products[$product] ?? [0, 100_000, 1_000_000];
        [$city, $state, $pincode] = self::Cities[mt_rand(0, count(self::Cities) - 1)];
        $consentSource = match ($source) {
            LeadSource::Facebook, LeadSource::Instagram => ConsentSource::MetaLeadForm,
            LeadSource::PartnerApi => ConsentSource::PartnerApi,
            LeadSource::Website, self::InteriorSource => ConsentSource::Website,
            default => ConsentSource::Operator,
        };
        $consents = [new ConsentStatement(ConsentPurpose::LeadContact, $mayContact ? ConsentStatus::Granted : ConsentStatus::Denied, $consentSource, ConsentChannel::Any, self::ContactWording, $receivedAt)];

        if ($mayContact && mt_rand(1, 100) <= 70) {
            $consents[] = new ConsentStatement(ConsentPurpose::Marketing, ConsentStatus::Granted, $consentSource, ConsentChannel::Any, self::MarketingWording, $receivedAt);
            $consents[] = new ConsentStatement(ConsentPurpose::AdMeasurement, ConsentStatus::Granted, $consentSource, ConsentChannel::Any, 'Share my enquiry with ad platforms to measure the ads.', $receivedAt);
        }

        return $this->at($receivedAt, fn (): Lead => app(LeadIntake::class)->ingest(new IncomingLead(
            source: $this->sources[$source],
            name: $name,
            mobile: $mobile,
            rawMobile: $mobile,
            email: str($name)->slug('.').$number.'@'.self::EmailDomain,
            product: $source === self::InteriorSource ? null : $product,
            amount: $source === self::InteriorSource ? null : (float) (round(mt_rand($least, $most) / 50_000) * 50_000),
            city: $city,
            state: $state,
            pincode: $pincode,
            employmentType: mt_rand(1, 100) <= 72 ? 'salaried' : 'self_employed',
            monthlyIncome: (float) (mt_rand(45, 220) * 1000),
            externalId: 'demo-'.$number,
            formType: $form,
            submittedAt: $receivedAt,
            attribution: $attribution,
            extra: ['sample' => true],
            workspaceId: $client?->getKey(),
            consents: $consents,
        ))->lead)->refresh();
    }

    private function product(): string
    {
        $point = mt_rand(1, 100);

        foreach (self::Products as $code => [$share]) {
            $point -= $share;

            if ($point <= 0) {
                return $code;
            }
        }

        return 'home_loan';
    }

    /**
     * What the sales team did with the lead in the LMS, as far as the lead's
     * age allows. Each step reaches fewer leads than the one before.
     */
    private function progress(Lead $lead, CarbonImmutable $receivedAt): void
    {
        if ($lead->distribution_status !== DistributionStatus::Delivered) {
            return;
        }

        $amount = (float) ($lead->amount ?? 1_000_000);
        $lenders = ['Sample Bank', 'Example Housing Finance', 'Demo Co-operative Bank'];
        $lender = $lenders[mt_rand(0, 2)];
        $steps = [
            // [days after arrival, chance to go on in %, when it goes on, when it stops]
            [1, 78, ['follow_up_status' => 'Interested'], ['follow_up_status' => mt_rand(0, 1) === 0 ? 'Not Interested' : 'No Response']],
            [2, 78, ['follow_up_status' => 'Eligible', 'eligibility_status' => 'eligible'], ['follow_up_status' => 'Not Eligible', 'eligibility_status' => 'not_eligible']],
            [5, 74, ['journey_status' => 'not_started'], ['follow_up_status' => 'Dropped']],
            [8, 92, ['journey_status' => 'underwriting', 'underwriting_status' => 'in_process', 'lender' => $lender], ['journey_status' => 'dropped']],
            [14, 76, ['journey_status' => 'approved', 'underwriting_status' => 'approved', 'approved_amount' => round($amount * 0.9, -4)], ['journey_status' => 'not_approved', 'underwriting_status' => 'rejected']],
            [22, 84, ['disbursal_status' => 'disbursed', 'disbursed_amount' => round($amount * 0.9, -4)], ['disbursal_status' => 'on_hold']],
        ];

        foreach ($steps as $index => [$after, $chance, $next, $stop]) {
            $when = $receivedAt->addDays($after)->setTime(mt_rand(10, 17), mt_rand(0, 59));

            if ($when->gte($this->daysAgo(0, '00:00'))) {
                return;
            }

            $goesOn = mt_rand(1, 100) <= $chance;
            $state = $goesOn ? $next : $stop;

            if (isset($state['disbursed_amount'])) {
                $state['disbursed_at'] = $when->toIso8601String();
            }

            $this->at($when, fn () => app(LmsEventProcessor::class)->applySnapshot($lead->refresh(), [
                'lms_record_type' => 'ai_customer_record',
                'lms_record_id' => $lead->lms_record_id,
                ...$state,
            ], $index + 1));

            if (! $goesOn) {
                return;
            }
        }
    }

    /**
     * The answers an LMS can give, and the leads that are never sent.
     */
    private function specialCases(): void
    {
        $client = $this->client(self::LendingClient);
        $website = [LeadSource::Website, 'enquiry', ['page_path' => '/home-loan']];

        $this->capture($website, $client, $this->daysAgo(6, '11:20'), mobile: '9000010000', name: 'Rejected Sample');
        $this->capture($website, $client, $this->daysAgo(5, '15:05'), mobile: '9000019999', name: 'Duplicate Sample');
        $this->capture($website, $client, $this->daysAgo(1, '17:40'), mobile: '9000015000', name: 'Outage Sample');
        $this->capture($website, $client, $this->daysAgo(4, '12:10'), name: 'No Consent Sample', mayContact: false);

        // The same person again: no second lead, a second enquiry on the first.
        $first = $this->capture($website, $client, $this->daysAgo(3, '10:00'), mobile: '9000018801', name: 'Returning Sample');
        $this->capture([LeadSource::Facebook, null, ['platform' => 'facebook', 'campaign_id' => '120210000001', 'campaign_name' => 'Home loans – lead form']], $client, $this->daysAgo(2, '19:30'), mobile: '9000018801', name: 'Returning Sample', product: $first->product?->code);
    }

    private function reviewQueue(): void
    {
        $client = $this->client(self::LendingClient);
        $reviewer = app(LeadReviewer::class);
        $by = $this->member('operations');
        $leads = [];

        foreach ([[4, '11:00'], [4, '11:20'], [3, '12:15'], [2, '13:00'], [1, '15:30'], [1, '16:10']] as [$daysAgo, $time]) {
            $leads[] = $this->capture([self::ReviewedSource, null, []], $client, $this->daysAgo($daysAgo, $time), product: 'home_loan');
        }

        $this->at($this->daysAgo(4, '14:00'), function () use ($reviewer, $leads, $by): void {
            $delivery = $reviewer->approve($leads[0], $by, 'Spoke to the customer: genuine, wants a call this week.');

            if ($delivery !== null) {
                app(OutboundDispatcher::class)->dispatch($delivery);
            }
        });
        $this->at($this->daysAgo(4, '14:05'), fn () => $reviewer->reject($leads[1], $by, RejectionReason::FakeDetails, 'The number belongs to someone else.'));
    }

    private function openPool(): void
    {
        $client = $this->client(self::LendingClient);
        $claims = app(PoolClaimService::class);
        $direct = [LeadSource::Direct, null, []];

        $claimed = $this->capture($direct, $client, $this->daysAgo(2, '11:00'), product: 'personal_loan');
        $this->at($this->daysAgo(2, '11:07'), fn () => $claims->claim((string) $claimed->central_lead_id, 'E102', 'Sneha Patil'));

        foreach ([50, 35, 10] as $minutesAgo) {
            $this->capture($direct, $client, CarbonImmutable::now()->subMinutes($minutesAgo), product: 'personal_loan');
        }
    }

    /**
     * Enquiries no LMS receives: the team records what happened.
     */
    private function interiorLeads(): void
    {
        $client = $this->client(self::NewClient);
        $recorder = app(SalesOutcomeRecorder::class);
        $by = $this->member('manager');
        $channel = [self::InteriorSource, 'design_enquiry', ['page_url' => 'https://www.urbannest.example/contact', 'page_path' => '/contact', 'utm_source' => 'google', 'utm_medium' => 'organic']];
        $record = fn (Lead $lead, int $daysAgo, array $progress) => $this->at($this->daysAgo($daysAgo, '16:00'), fn () => $recorder->record($lead->refresh(), $progress, $by));

        $won = $this->capture($channel, $client, $this->daysAgo(21, '10:30'));
        $record($won, 20, ['milestone' => LmsMilestone::Contacted->value, 'note' => 'Wants a 2BHK done before the wedding season.']);
        $record($won, 18, ['milestone' => LmsMilestone::Qualified->value]);
        $record($won, 10, ['milestone' => LmsMilestone::Approved->value, 'amount' => 850000, 'note' => 'Quote accepted.']);

        $lost = $this->capture($channel, $client, $this->daysAgo(16, '12:10'));
        $record($lost, 15, ['milestone' => LmsMilestone::Contacted->value]);
        $record($lost, 13, ['outcome' => LmsOutcome::NotInterested->value, 'note' => 'Budget too small for now.']);

        foreach ([9, 7, 5, 3, 1] as $daysAgo) {
            $this->capture($channel, $client, $this->daysAgo($daysAgo, '13:45'));
        }
    }

    private function imports(): void
    {
        $by = $this->member('operations');
        $client = $this->client(self::LendingClient);

        $this->at($this->daysAgo(8, '10:00'), fn () => $this->importLeads($by, $client));
        $this->at($this->daysAgo(2, '17:00'), fn () => $this->importOutcomes($by));
    }

    private function importLeads(User $by, Workspace $client): void
    {
        $rows = [
            ['Name', 'Mobile', 'Email', 'Loan Type', 'Amount', 'City', 'Lead ID'],
            ['Harish Rao', '9000020001', 'harish.rao@'.self::EmailDomain, 'Home Loan', '4500000', 'Pune', 'FAIR-1'],
            ['Sunita Mishra', '9000020002', 'sunita.mishra@'.self::EmailDomain, 'Home Loan', '3200000', 'Mumbai', 'FAIR-2'],
            ['Peter Dsouza', '9000020003', 'peter.dsouza@'.self::EmailDomain, 'LAP', '2500000', 'Thane', 'FAIR-3'],
            ['Wrong Number', '12345', '', 'Home Loan', '3000000', 'Mumbai', 'FAIR-4'],
            ['', '9000020005', '', 'Home Loan', '2800000', 'Pune', 'FAIR-5'],
            ['Asha Pillai', '9000020006', 'asha.pillai@'.self::EmailDomain, 'Business Loan', '1500000', 'Nashik', 'FAIR-6'],
        ];
        $imports = app(LeadImportManager::class);
        $import = $imports->prepare($this->csv('demo-property-fair.csv', $rows), 'property-fair-visitors.csv', $this->sources[LeadSource::ManualImport], $client->getKey(), $by);
        $imports->start($import, $import->column_map, true, 'I agree to be contacted about a home loan.', $by);
    }

    private function importOutcomes(User $by): void
    {
        $open = Lead::query()->where('lead_source_id', $this->sources[self::InteriorSource]->getKey())->whereNull('lms_milestone')->oldest('received_at')->limit(3)->get();
        $rows = [['Reference', 'Step reached', 'Outcome', 'Amount', 'Date', 'Note']];

        foreach ($open as $index => $lead) {
            $rows[] = [$lead->reference, $index === 0 ? 'Qualified' : 'Contacted', '', '', $lead->received_at->addDay()->format('d/m/Y'), 'From the showroom sheet'];
        }

        $rows[] = ['FH-0000-UNKNOWN', 'Contacted', '', '', '', 'A row with a wrong reference, to show the error'];
        $imports = app(OutcomeImportManager::class);
        $import = $imports->prepare($this->csv('demo-outcomes.csv', $rows), 'showroom-outcomes.csv', $by);
        $imports->start($import, $import->column_map, $by);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function csv(string $name, array $rows): string
    {
        $path = config('fynnhub.imports.directory').'/'.$name;
        $lines = array_map(fn (array $row): string => implode(',', array_map(fn (string $cell): string => str_contains($cell, ',') ? '"'.$cell.'"' : $cell, $row)), $rows);
        Storage::disk((string) config('fynnhub.imports.disk'))->put($path, implode("\n", $lines)."\n");

        return $path;
    }
}
