<?php

use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\LmsMilestone;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessagePurpose;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Pages\ClientsOverview;
use App\Filament\Pages\LeadRouting;
use App\Filament\Pages\MarketingPerformance;
use App\Models\Campaign;
use App\Models\DistributionDecision;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LmsEmployee;
use App\Models\MarketingMessage;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Marketing\LinkTracker;
use App\Services\Reports\DistributionReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('shows lead routing for the chosen period', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'Ravi Kumar']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E2', 'name' => 'Meera Shah']);
    $decide = fn (string $employee, CarbonImmutable $at): DistributionDecision => DistributionDecision::query()->create([
        'lead_id' => Lead::factory()->create()->id,
        'strategy' => DistributionStrategy::Weighted,
        'outcome' => DecisionOutcome::Confirmed,
        'requested_lms_employee_id' => $employee,
        'decided_at' => $at,
    ]);
    $decide('E1', CarbonImmutable::now());
    $decide('E2', CarbonImmutable::now()->subDays(40));

    Livewire::test(LeadRouting::class)
        ->assertSee('Performance-weighted')
        ->assertSee('Ravi Kumar')
        ->assertDontSee('Meera Shah')
        ->fillForm(['startDate' => now()->subDays(45)->toDateString()])
        ->assertSee('Meera Shah');
});

it('shows each employee\'s time to confirm, capacity and sales outcomes on lead routing', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'UTC'));
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'Ravi Kumar']);
    $lead = Lead::factory()->create(['lms_milestone' => LmsMilestone::Disbursed]);
    LeadLmsState::query()->create(['lead_id' => $lead->id, 'assignee_lms_id' => 'E1', 'disbursed_amount' => 500000]);
    DistributionDecision::query()->create([
        'lead_id' => $lead->id,
        'strategy' => DistributionStrategy::Fcfs,
        'outcome' => DecisionOutcome::Confirmed,
        'requested_lms_employee_id' => 'E1',
        'candidates' => [['lms_employee_id' => 'E1', 'active_leads' => 3, 'max_active_leads' => 10, 'assigned_today' => 1, 'daily_limit' => 5], ['lms_employee_id' => 'E2', 'name' => 'Asha Rao']],
        'decided_at' => now(),
        'resolved_at' => now()->addMinutes(12),
    ]);

    Livewire::test(LeadRouting::class)
        ->assertSeeInOrder([
            'Median time to confirm', '12.0 min',
            'Capacity when leads were routed',
            'Asha Rao', '0 (0.0%)', 'No limit', '0 of no limit', '0 of no limit', '15 Dec 2026, 17:30',
            'Ravi Kumar', '0 (0.0%)', '30.0%', '3 of 10', '1 of 5', '15 Dec 2026, 17:30',
            'Sales outcomes by employee', 'Ravi Kumar', '₹5,00,000.00', '100.0%',
        ])
        ->assertDontSee('Only the latest');
});

it('reads capacity from the latest routing decisions only, and says so', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $decision = DistributionDecision::query()->create([
        'lead_id' => Lead::factory()->create()->id,
        'strategy' => DistributionStrategy::Fcfs,
        'outcome' => DecisionOutcome::Confirmed,
        'candidates' => [['lms_employee_id' => 'E9', 'name' => 'Oldest']],
        'decided_at' => now()->subDays(2),
    ]);
    $row = [...collect($decision->getAttributes())->except('id')->all(), 'candidates' => json_encode([['lms_employee_id' => 'E1', 'name' => 'Newer']]), 'decided_at' => now()->subDay()];

    foreach (array_chunk(range(1, DistributionReport::MaxCapacityLists), 500) as $chunk) {
        DB::table('distribution_decisions')->insert(array_fill(0, count($chunk), $row));
    }

    Livewire::test(LeadRouting::class)
        ->assertSee('Only the latest 5,000 routing decisions in this period are counted.')
        ->assertViewHas('capacity', fn (array $capacity): bool => $capacity['decisions'] === 5000 && $capacity['rows']->pluck('employee')->all() === ['Newer']);
});

it('puts each brand side by side for the chosen month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Asia/Kolkata'));
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    Workspace::factory()->create(['name' => 'Zeta Motors']);
    Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Kolkata')]);

    Livewire::test(ClientsOverview::class)
        ->assertSee('Brands overview')
        ->assertSee('December 2026')
        ->assertSee('Zeta Motors')
        ->assertViewHas('rows', fn ($rows): bool => $rows->sum('received') === 0)
        ->fillForm(['month' => '2026-11'])
        ->assertSee('November 2026')
        ->assertViewHas('rows', fn ($rows): bool => $rows->sum('received') === 1);
});

it('offers this month in the organisation\'s timezone, and falls back to it for a month that does not exist', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:30', 'Asia/Kolkata'));
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    Livewire::test(ClientsOverview::class)
        ->assertFormSet(['month' => '2027-01'])
        ->assertFormFieldExists('month', fn ($field): bool => array_key_first($field->getOptions()) === '2027-01')
        ->set('filters.month', '2026-13')
        ->assertSee('January 2027');
});

it('shows campaign messages for one brand when asked', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $campaign = Campaign::factory()->create(['name' => 'Diwali offer']);
    $other = Workspace::factory()->create(['name' => 'Zeta Motors']);
    foreach ([$campaign->workspace_id, $other->id] as $workspaceId) {
        $lead = Lead::factory()->create(['workspace_id' => $workspaceId]);
        MarketingMessage::query()->create([
            'workspace_id' => $workspaceId,
            'campaign_id' => $workspaceId === $campaign->workspace_id ? $campaign->id : null,
            'contact_id' => $lead->contact_id,
            'lead_id' => $lead->id,
            'channel' => 'email',
            'purpose' => MessagePurpose::Marketing,
            'status' => MarketingMessageStatus::Sent,
            'sent_at' => now(),
        ]);
    }

    app(LinkTracker::class)->record(MarketingMessage::query()->where('campaign_id', $campaign->id)->sole(), 'https://fynnedge.example/offer');

    Livewire::test(MarketingPerformance::class)
        ->assertSee(['Diwali offer', 'Clicked'])
        ->assertViewHas('totals', fn (array $totals): bool => $totals['sent'] === 2 && $totals['clicked'] === 1)
        ->assertViewHas('campaigns', fn (Collection $campaigns): bool => $campaigns->sole()['clicked'] === 1)
        ->fillForm(['workspaceId' => $other->id])
        ->assertViewHas('totals', fn (array $totals): bool => $totals['sent'] === 1)
        ->assertDontSee('Diwali offer');
});

it('keeps campaigns and workflows from a plan without marketing automation', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('filament.admin.pages.marketing-performance'))
        ->assertForbidden();
});
