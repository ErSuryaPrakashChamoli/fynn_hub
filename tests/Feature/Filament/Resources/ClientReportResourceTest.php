<?php

use App\Enums\ClientReportStatus;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\ClientReports\ClientReportResource;
use App\Filament\Resources\ClientReports\Pages\ListClientReports;
use App\Filament\Resources\ClientReports\Pages\ViewClientReport;
use App\Models\ClientReport;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiReply;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Asia/Kolkata'));
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Homes']);
    $this->otherWorkspace = Workspace::factory()->create();
    $this->client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->client->id)->sole()->workspaces()->sync([$this->workspace->id]);
});

it('prepares last month\'s report for a client by default and opens it', function () {
    $this->actingAs($this->manager);

    $page = Livewire::test(ListClientReports::class)
        ->mountAction('prepare')
        ->assertSchemaStateSet(['month' => '2026-11-01'])
        ->fillForm(['workspace_id' => $this->workspace->id])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $report = ClientReport::query()->sole();
    $page->assertRedirect(ClientReportResource::getUrl('view', ['record' => $report]));
    expect($report)->workspace_id->toBe($this->workspace->id)->month->toDateString()->toBe('2026-11-01')->status->toBe(ClientReportStatus::Draft);
});

it('starts the summary from an AI suggestion that is kept only once the member saves it', function () {
    aiAnswers(new AiReply('Leads rose to 120 from 95 in October.', 'claude-opus-5-5', 700, 40));
    switchOnAiDrafting();
    $report = ClientReport::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    $page = Livewire::test(ViewClientReport::class, ['record' => $report->id])
        ->callAction('suggestSummary', ['guidance' => 'Mention the festive campaign'])
        ->assertActionMounted('writeSummary')
        ->assertSchemaStateSet(['summary' => 'Leads rose to 120 from 95 in October.'])
        ->assertMountedActionModalSee('Suggested by AI from the figures below');

    expect($report->fresh()->summary)->toBeNull();

    $page->fillForm(['summary' => 'Leads rose to 120 from 95 in October, after the festive campaign.'])
        ->callMountedAction()
        ->assertNotified('Summary saved');

    expect($report->fresh()->summary)->toBe('Leads rose to 120 from 95 in October, after the festive campaign.');
});

it('offers the AI suggestion only when AI drafting is available', function () {
    $report = ClientReport::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    Livewire::test(ViewClientReport::class, ['record' => $report->id])
        ->assertActionHidden('suggestSummary')
        ->assertActionVisible('writeSummary');
});

it('publishes a report only with its summary written, then shows it to the client\'s users', function () {
    $report = ClientReport::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    Livewire::test(ViewClientReport::class, ['record' => $report->id])
        ->callAction('publish')
        ->assertNotified('Not published');

    expect($report->fresh()->status)->toBe(ClientReportStatus::Draft);

    $report->update(['summary' => 'Leads rose to 120.']);

    Livewire::test(ViewClientReport::class, ['record' => $report->id])
        ->callAction('publish')
        ->assertNotified('Published')
        ->assertActionHidden('publish')
        ->assertActionHidden('writeSummary')
        ->assertActionVisible('withdraw');

    expect($report->fresh()->status)->toBe(ClientReportStatus::Published);
});

it('shows a client user only the published reports of their own workspace, without the team\'s actions', function () {
    $published = ClientReport::factory()->published()->create(['workspace_id' => $this->workspace->id]);
    $draft = ClientReport::factory()->create(['workspace_id' => $this->workspace->id, 'month' => '2026-10-01']);
    $otherClient = ClientReport::factory()->published()->create(['workspace_id' => $this->otherWorkspace->id]);
    $this->actingAs($this->client);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ListClientReports::class)
        ->assertCanSeeTableRecords([$published])
        ->assertCanNotSeeTableRecords([$draft, $otherClient])
        ->assertActionHidden('prepare');

    Livewire::test(ViewClientReport::class, ['record' => $published->id])
        ->assertSee(['Leads rose to 120 from 95 in October.', 'Leads received', '120', '45,000.00'])
        ->assertActionHidden('withdraw')
        ->assertActionHidden('writeSummary');

    $this->get(ClientReportResource::getUrl('view', ['record' => $draft]))->assertNotFound();
    $this->get(ClientReportResource::getUrl('view', ['record' => $otherClient]))->assertNotFound();
});

it('lets team members who view clients read reports, and only those who manage clients prepare them', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $report = ClientReport::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($analyst);

    Livewire::test(ListClientReports::class)
        ->assertCanSeeTableRecords([$report])
        ->assertActionHidden('prepare');

    Livewire::test(ViewClientReport::class, ['record' => $report->id])
        ->assertActionHidden('writeSummary')
        ->assertActionHidden('publish');
});

it('is not offered on plans without client workspaces', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs($this->manager)->get(ClientReportResource::getUrl())->assertForbidden();
});
