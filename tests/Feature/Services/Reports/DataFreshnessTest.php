<?php

use App\Enums\DataSource;
use App\Enums\StatusHistoryKind;
use App\Models\Lead;
use App\Models\Workspace;
use App\Services\Leads\LeadTimeline;
use App\Services\Reports\DataFreshness;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('says when each source last received data, within the clients a member can see', function () {
    $theirs = Workspace::factory()->create();
    $ours = Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-12-10 09:00', 'UTC')]);
    $other = Lead::factory()->create(['workspace_id' => $theirs->id, 'received_at' => CarbonImmutable::parse('2026-12-12 09:00', 'UTC')]);
    app(LeadTimeline::class)->record($ours, StatusHistoryKind::Lms, 'Qualified', null, 'qualified', occurredAt: CarbonImmutable::parse('2026-12-11 09:00', 'UTC'));
    app(LeadTimeline::class)->record($other, StatusHistoryKind::Lms, 'Qualified', null, 'qualified', occurredAt: CarbonImmutable::parse('2026-12-13 09:00', 'UTC'));

    expect(app(DataFreshness::class)->latest(DataSource::Leads)?->toDateString())->toBe('2026-12-12')
        ->and(app(DataFreshness::class)->latest(DataSource::LmsProgress)?->toDateString())->toBe('2026-12-13');

    TenantContext::restrictToWorkspaces([$ours->workspace_id]);

    expect(app(DataFreshness::class)->describe([DataSource::Leads, DataSource::LmsProgress, DataSource::Website]))->toBe([
        ['source' => DataSource::Leads, 'label' => 'Last lead received', 'as_of' => '10 Dec 2026, 14:30'],
        ['source' => DataSource::LmsProgress, 'label' => 'Last LMS update', 'as_of' => '11 Dec 2026, 14:30'],
        ['source' => DataSource::Website, 'label' => 'Last event received', 'as_of' => null],
    ]);
});
