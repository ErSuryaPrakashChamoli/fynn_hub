<?php

use App\Enums\AiOutcome;
use App\Enums\AnalysisKind;
use App\Enums\Plan;
use App\Enums\ReportDimension;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\AdPerformance;
use App\Filament\Resources\AnalysisNotes\AnalysisNoteResource;
use App\Filament\Resources\AnalysisNotes\Pages\ListAnalysisNotes;
use App\Filament\Resources\AnalysisNotes\Pages\ViewAnalysisNote;
use App\Filament\Resources\CustomReports\Pages\ViewCustomReport;
use App\Filament\Resources\SeoProjects\Pages\ViewSeoProject;
use App\Filament\Resources\SocialAccounts\Pages\ListSocialAccounts;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\AnalysisNote;
use App\Models\CustomReport;
use App\Models\Lead;
use App\Models\Membership;
use App\Models\Publication;
use App\Models\PublicationInsight;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiReply;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Kolkata'));
    $this->manager = User::factory()->role(UserRole::AccountManager)->create(['name' => 'Meera Iyer']);
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Finance']);
});

it('says a draft is AI\'s until a member has checked it, beside its figures', function () {
    $note = AnalysisNote::factory()->create(['workspace_id' => $this->workspace->id, 'body' => "Home loans <b>lead</b>.\nCut cars."]);
    $this->actingAs($this->manager);

    $page = Livewire::test(ViewAnalysisNote::class, ['record' => $note->getRouteKey()])
        ->assertSee('AI draft, not checked')
        ->assertSee('It can be wrong: check every statement')
        ->assertSeeHtml('Home loans &lt;b&gt;lead&lt;/b&gt;.<br')
        ->assertSee('INR 45,000.00')
        ->callAction('check', data: ['title' => 'November campaigns', 'body' => 'Home loans brought 120 leads.'])
        ->assertHasNoFormErrors()
        ->assertNotified('Saved as checked');

    $page->assertSee('Checked by Meera Iyer, 14 Dec 2026')->assertDontSee('It can be wrong');

    expect($note->fresh())->title->toBe('November campaigns')->body->toBe('Home loans brought 120 leads.')->checked_by_user_id->toBe($this->manager->id);

    $page->callAction(DeleteAction::class)->assertRedirect(AnalysisNoteResource::getUrl('index'));

    expect(AnalysisNote::query()->count())->toBe(0);
});

it('lists notes with what is still to be checked', function () {
    $draft = AnalysisNote::factory()->create();
    $checked = AnalysisNote::factory()->checked()->create();
    $this->actingAs($this->manager);

    Livewire::test(ListAnalysisNotes::class)
        ->assertCanSeeTableRecords([$draft, $checked])
        ->filterTable('checked_at', false)
        ->assertCanSeeTableRecords([$draft])
        ->assertCanNotSeeTableRecords([$checked]);
});

it('lets those who see marketing read notes and only those who manage it change them', function () {
    $note = AnalysisNote::factory()->create(['workspace_id' => $this->workspace->id]);
    $url = AnalysisNoteResource::getUrl('view', ['record' => $note]);
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create())->get($url)->assertOk();

    Livewire::test(ViewAnalysisNote::class, ['record' => $note->getRouteKey()])->assertActionHidden('check')->assertActionHidden(DeleteAction::class);

    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($client)->get($url)->assertForbidden();

    $this->organization->update(['plan' => Plan::Trial]);
    $this->actingAs($this->manager)->get($url)->assertForbidden();
});

it('hides notes about every client, or another one, from members limited to some', function () {
    $mine = AnalysisNote::factory()->create(['workspace_id' => $this->workspace->id]);
    $theirs = AnalysisNote::factory()->create();
    $everyone = AnalysisNote::factory()->create(['workspace_id' => null]);
    $this->actingAs($this->manager);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ListAnalysisNotes::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs, $everyone]);
});

it('analyses an SEO project, a social account and a custom report from their own screens', function () {
    $ai = aiAnswers(...array_fill(0, 3, new AiReply('Draft.', 'claude-opus-5-5', 900, 300)));
    switchOnAiAnalysis();
    $this->actingAs($this->manager);
    $project = SeoProject::factory()->create(['workspace_id' => $this->workspace->id]);
    SeoKeyword::factory()->create(['seo_project_id' => $project->id, 'keyword' => 'home loan pune']);
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id]);
    PublicationInsight::factory()->create(['publication_id' => Publication::factory()->published(now()->subDays(80))->create(['social_account_id' => $account->id])->id]);
    Lead::factory()->create();
    $report = CustomReport::factory()->create(['name' => 'Sources']);

    $seo = Livewire::test(ViewSeoProject::class, ['record' => $project->getRouteKey()])->callAction('analyse', data: ['guidance' => 'Look at Pune'])->assertHasNoFormErrors();
    $seo->assertRedirect(AnalysisNoteResource::getUrl('view', ['record' => AnalysisNote::query()->sole()]));
    Livewire::test(ListSocialAccounts::class)->callAction(TestAction::make('analyse')->table($account))->assertHasNoFormErrors();
    Livewire::test(ViewCustomReport::class, ['record' => $report->getRouteKey(), 'startDate' => '2026-12-01', 'endDate' => '2026-12-14'])->callAction('analyse')->assertHasNoFormErrors();

    expect(AnalysisNote::query()->orderBy('id')->get()->map(fn (AnalysisNote $note): array => [$note->kind, $note->subject->is(match ($note->kind) {
        AnalysisKind::Seo => $project,
        AnalysisKind::Posts => $account,
        default => $report,
    }), $note->period_from?->toDateString()])->all())->toBe([
        [AnalysisKind::Seo, true, null],
        [AnalysisKind::Posts, true, '2026-09-16'],
        [AnalysisKind::Leads, true, '2026-12-01'],
    ])
        ->and($ai->prompts[0]->input)->toContain('home loan pune')->toContain('Look at Pune')
        ->and($ai->prompts[2]->input)->toContain('Leads received (All leads)');
});

it('analyses paid campaigns of one client, and asks which when there are several', function () {
    $ai = aiAnswers(new AiReply('Draft.', 'claude-opus-5-5', 900, 300));
    switchOnAiAnalysis();
    $other = Workspace::factory()->create();
    AdSpendSnapshot::factory()->create(['ad_account_id' => AdAccount::factory()->create(['workspace_id' => $this->workspace->id])->id, 'date' => '2026-12-05', 'campaign_name' => 'Ours']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => AdAccount::factory()->create(['workspace_id' => $other->id])->id, 'date' => '2026-12-05', 'campaign_name' => 'Others']);
    $this->actingAs($this->manager);

    $page = Livewire::test(AdPerformance::class)->callAction('analyse')->assertNotified('No analysis');

    expect($ai->prompts)->toBe([]);

    $page->unmountAction()->fillForm(['workspace_id' => $this->workspace->id])->callAction('analyse')->assertHasNoFormErrors();

    expect(AnalysisNote::query()->sole())->workspace_id->toBe($this->workspace->id)->period_from->toDateString()->toBe('2026-12-01')
        ->and($ai->prompts[0]->input)->toContain('Ours')->not->toContain('Others');
});

it('looks up once whether to offer analysis, however many accounts are listed', function () {
    aiAnswers();
    $this->organization->update(['plan' => Plan::Agency]);
    switchOnAiAnalysis();
    $this->actingAs($this->manager);
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListSocialAccounts::class)->assertOk();

        return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'usage_counters'))->count();
    };
    SocialAccount::factory()->create(['workspace_id' => $this->workspace->id]);
    $forOne = $queries();
    SocialAccount::factory()->count(5)->create(['workspace_id' => $this->workspace->id]);

    expect($forOne)->toBeGreaterThan(0)->and($queries())->toBe($forOne);
});

it('offers analysis only where it can be used, and says why one failed', function () {
    $project = SeoProject::factory()->create(['workspace_id' => $this->workspace->id]);
    SeoKeyword::factory()->create(['seo_project_id' => $project->id]);
    $byEmployee = CustomReport::factory()->create(['dimension' => ReportDimension::Employee]);
    aiAnswers(new AiDraftFailed('The AI service is busy. Try again in a minute.', AiOutcome::Busy));
    switchOnAiDrafting();
    $this->actingAs($this->manager);
    $page = fn () => Livewire::test(ViewSeoProject::class, ['record' => $project->getRouteKey()]);

    $page()->assertActionHidden('analyse');

    switchOnAiAnalysis();

    $page()->assertActionVisible('analyse')->callAction('analyse')->assertNotified('No analysis');
    Livewire::test(ViewCustomReport::class, ['record' => $byEmployee->getRouteKey()])->assertActionHidden('analyse');

    expect(AnalysisNote::query()->count())->toBe(0);

    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $page()->assertActionHidden('analyse');
});
