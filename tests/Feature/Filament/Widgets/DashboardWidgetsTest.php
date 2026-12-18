<?php

use App\Enums\AlertStatus;
use App\Enums\DistributionStatus;
use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\UserRole;
use App\Filament\Widgets\IntegrationHealthOverview;
use App\Filament\Widgets\LeadIntakeOverview;
use App\Filament\Widgets\LeadsByProductChart;
use App\Filament\Widgets\LeadsBySourceChart;
use App\Filament\Widgets\LeadsTrendChart;
use App\Filament\Widgets\LmsProgressOverview;
use App\Models\Alert;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $website = LeadSource::factory()->website()->create();
    Lead::factory()->count(3)->for($website, 'source')->create(['distribution_status' => DistributionStatus::Delivered, 'lms_milestone' => LmsMilestone::Approved]);
    Lead::factory()->for($website, 'source')->create(['distribution_status' => DistributionStatus::Pending]);
    Alert::factory()->create(['status' => AlertStatus::Open]);
});

it('shows lead intake and LMS progress for the filtered period', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $filters = ['startDate' => now()->subDays(6)->toDateString(), 'endDate' => now()->toDateString()];

    Livewire::test(LeadIntakeOverview::class, ['pageFilters' => $filters])
        ->assertSee('Leads received')
        ->assertSeeInOrder(['Website', '4']);

    Livewire::test(LmsProgressOverview::class, ['pageFilters' => $filters])
        ->assertSeeInOrder(['Accepted by LMS', '3', '75% of leads'])
        ->assertSeeInOrder(['Pending delivery', '1']);
});

it('counts today\'s leads with the dashboard\'s filters', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    Lead::factory()->create(['channel' => LeadChannel::Facebook]);

    expect(Livewire::test(LeadIntakeOverview::class, ['pageFilters' => ['channel' => LeadChannel::Facebook->value]])->html())
        ->toMatch('/Received today\s*<\/span>.*?stat-value">\s*1\s*</s');
});

it('renders the lead charts', function (string $widget) {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    Livewire::test($widget, ['pageFilters' => []])->assertOk();
})->with([LeadsTrendChart::class, LeadsBySourceChart::class, LeadsByProductChart::class]);

it('shows integration health to monitoring roles only', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    Livewire::test(IntegrationHealthOverview::class)->assertSee('1 open alert(s)');

    expect(IntegrationHealthOverview::canView())->toBeTrue();

    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    expect(IntegrationHealthOverview::canView())->toBeFalse();
});
