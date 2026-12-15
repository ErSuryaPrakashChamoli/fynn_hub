<?php

use App\Enums\Metric;
use App\Enums\UserRole;
use App\Models\Lead;
use App\Models\User;
use App\Services\Reports\LeadReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('defines every lead report column under the name the report uses', function () {
    foreach (LeadReport::Columns as $column => $label) {
        expect(Metric::tryFrom($column)?->getLabel())->toBe($label);
    }
});

it('explains every metric with where its data comes from and how fresh it is', function () {
    Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-12-16 01:30', 'Asia/Kolkata')->utc()]);

    $this->actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->get(route('filament.admin.pages.metric-definitions'))
        ->assertOk()
        ->assertSee(array_map(fn (Metric $metric): string => $metric->getLabel(), Metric::cases()))
        ->assertSee(Metric::CostPerQualifiedLead->getDescription())
        ->assertSee('Last lead received: 16 Dec 2026, 01:30')
        ->assertSee('Last import or sync: no data yet');
});

it('is closed to members who cannot see reports', function () {
    $this->actingAs(User::factory()->role(UserRole::Employee)->create())
        ->get(route('filament.admin.pages.metric-definitions'))
        ->assertForbidden();
});
