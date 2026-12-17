<?php

use App\Enums\DataSource;
use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\MarketingMessageStatus;
use App\Enums\PublicationStatus;
use App\Enums\StatusHistoryKind;
use App\Models\ClientRequest;
use App\Models\Deliverable;
use App\Models\DistributionDecision;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\Organization;
use App\Models\Publication;
use App\Models\SeoProject;
use App\Models\TimeEntry;
use App\Models\Website;
use App\Models\WebsiteEvent;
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

it('says when the websites a member can see last sent an event, never another organization\'s', function () {
    $event = fn (Website $website, string $at): WebsiteEvent => TenantContext::run($website->organization, fn (): WebsiteEvent => WebsiteEvent::query()->create([
        'website_id' => $website->id, 'occurred_at' => CarbonImmutable::parse($at, 'UTC'),
        'event' => 'page_view', 'visitor_id' => 'visitor-1', 'session_id' => 'session-1', 'path' => '/', 'device' => 'desktop',
    ]));
    $ours = Website::factory()->create();
    $hidden = Website::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);
    $foreign = TenantContext::run(Organization::factory()->create(), fn (): Website => Website::factory()->create());
    $event($ours, '2026-12-10 09:00');
    $event($hidden, '2026-12-11 09:00');
    $event($foreign, '2026-12-12 09:00');

    expect(app(DataFreshness::class)->latest(DataSource::Website)?->toDateTimeString())->toBe('2026-12-11 09:00:00');

    TenantContext::restrictToWorkspaces([$ours->workspace_id]);

    expect(app(DataFreshness::class)->describe([DataSource::Website]))->toBe([
        ['source' => DataSource::Website, 'label' => 'Last event received', 'as_of' => '10 Dec 2026, 14:30'],
    ]);
});

it('says when routing, messages, delivery, posts and requests last changed', function () {
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC');
    $ours = Lead::factory()->create();
    $theirs = Lead::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);
    $this->travelTo($at('2026-12-01 09:00'));
    Deliverable::factory()->create();
    $this->travelTo($at('2026-12-06 09:00'));
    ClientRequest::factory()->create();
    $this->travelBack();
    MarketingMessage::query()->create(['workspace_id' => $ours->workspace_id, 'contact_id' => $ours->contact_id, 'lead_id' => $ours->id, 'channel' => 'email', 'purpose' => 'marketing', 'status' => MarketingMessageStatus::Sent, 'sent_at' => $at('2026-12-02 09:00')]);
    Publication::factory()->create(['status' => PublicationStatus::Published, 'published_at' => $at('2026-12-03 09:00')]);
    $decide = fn (Lead $lead, string $time): DistributionDecision => DistributionDecision::query()->create(['lead_id' => $lead->id, 'strategy' => DistributionStrategy::Fcfs, 'outcome' => DecisionOutcome::Confirmed, 'decided_at' => $at($time)]);
    $decide($ours, '2026-12-04 09:00');
    $decide($theirs, '2026-12-05 09:00');

    expect(app(DataFreshness::class)->latest(DataSource::Distribution)?->toDateString())->toBe('2026-12-05');

    TenantContext::restrictToWorkspaces([$ours->workspace_id]);

    expect(collect(app(DataFreshness::class)->describe([DataSource::ServiceDelivery, DataSource::MarketingMessages, DataSource::SocialPublishing, DataSource::Distribution, DataSource::ClientRequests]))->pluck('as_of', 'label')->all())->toBe([
        'Last deliverable update' => '01 Dec 2026, 14:30',
        'Last message sent' => '02 Dec 2026, 14:30',
        'Last post published' => '03 Dec 2026, 14:30',
        'Last routing decision' => '04 Dec 2026, 14:30',
        'Last request update' => '06 Dec 2026, 14:30',
    ]);
});

it('says when invoices were issued and time and expenses last recorded, within the clients a member can see', function () {
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC');
    $ours = Workspace::factory()->create();
    $theirs = Workspace::factory()->create();
    Invoice::factory()->create(['workspace_id' => $ours->id, 'status' => 'issued', 'number' => 'INV/1', 'issued_at' => $at('2026-12-01 09:00')]);
    Invoice::factory()->create(['workspace_id' => $theirs->id, 'status' => 'issued', 'number' => 'INV/2', 'issued_at' => $at('2026-12-08 09:00')]);
    $this->travelTo($at('2026-12-02 09:00'));
    TimeEntry::factory()->forClient($ours->id)->create();
    $this->travelTo($at('2026-12-03 09:00'));
    Expense::factory()->create(['workspace_id' => $ours->id]);
    $this->travelTo($at('2026-12-09 09:00'));
    TimeEntry::factory()->forClient($theirs->id)->create();
    TimeEntry::factory()->create();
    Expense::factory()->create(['workspace_id' => $theirs->id]);
    Expense::factory()->create(['workspace_id' => null]);
    $this->travelBack();

    expect(app(DataFreshness::class)->latest(DataSource::Timesheets)?->toDateString())->toBe('2026-12-09')
        ->and(app(DataFreshness::class)->latest(DataSource::Expenses)?->toDateString())->toBe('2026-12-09');

    TenantContext::restrictToWorkspaces([$ours->id]);

    expect(collect(app(DataFreshness::class)->describe([DataSource::Invoicing, DataSource::Timesheets, DataSource::Expenses]))->pluck('as_of', 'label')->all())->toBe([
        'Last invoice issued' => '01 Dec 2026, 14:30',
        'Last time logged' => '02 Dec 2026, 14:30',
        'Last expense recorded' => '03 Dec 2026, 14:30',
    ]);
});

it('says when Google Analytics and Search Console figures were last imported, within the clients a member can see', function () {
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC');
    $ours = Workspace::factory()->create();
    $theirs = Workspace::factory()->create();
    Website::factory()->create(['workspace_id' => $ours->id])->forceFill(['ga4_imported_at' => $at('2026-12-01 09:00')])->save();
    Website::factory()->create(['workspace_id' => $theirs->id])->forceFill(['ga4_imported_at' => $at('2026-12-05 09:00')])->save();
    SeoProject::factory()->create(['workspace_id' => $ours->id])->forceFill(['search_console_imported_at' => $at('2026-12-02 09:00')])->save();
    SeoProject::factory()->create(['workspace_id' => $theirs->id])->forceFill(['search_console_imported_at' => $at('2026-12-06 09:00')])->save();
    TenantContext::run(Organization::factory()->create(), fn () => Website::factory()->create()->forceFill(['ga4_imported_at' => $at('2026-12-09 09:00')])->save());

    expect(app(DataFreshness::class)->latest(DataSource::GoogleAnalytics)?->toDateString())->toBe('2026-12-05')
        ->and(app(DataFreshness::class)->latest(DataSource::SearchConsole)?->toDateString())->toBe('2026-12-06');

    TenantContext::restrictToWorkspaces([$ours->id]);

    expect(collect(app(DataFreshness::class)->describe([DataSource::GoogleAnalytics, DataSource::SearchConsole]))->map(fn (array $source): array => [$source['source']->getLabel(), $source['label'], $source['as_of']])->all())->toBe([
        ['Google Analytics', 'Last import', '01 Dec 2026, 14:30'],
        ['Search Console', 'Last import', '02 Dec 2026, 14:30'],
    ]);
});
