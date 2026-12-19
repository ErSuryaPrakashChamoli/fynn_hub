<?php

use App\Enums\AiOutcome;
use App\Enums\ContentStage;
use App\Enums\Plan;
use App\Enums\ReviewDecision;
use App\Enums\ReviewStage;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\ContentCalendar;
use App\Filament\Resources\ContentItems\Pages\CreateContentItem;
use App\Filament\Resources\ContentItems\Pages\ListContentItems;
use App\Filament\Resources\ContentItems\Pages\ViewContentItem;
use App\Filament\Resources\ContentItems\RelationManagers\ReviewsRelationManager;
use App\Filament\Resources\ContentItems\RelationManagers\TasksRelationManager;
use App\Models\Asset;
use App\Models\ContentItem;
use App\Models\ContentTask;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiReply;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->designer = User::factory()->role(UserRole::Operations)->create();
    $this->workspace = Workspace::factory()->create(['account_manager_user_id' => $this->manager->id]);
    $this->otherWorkspace = Workspace::factory()->create();
    $this->client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->client->id)->sole()->workspaces()->sync([$this->workspace->id]);
});

/**
 * Act as the client user, limited to their workspace as the panel would.
 */
function actingAsContentClient(): void
{
    test()->actingAs(test()->client);
    TenantContext::restrictToWorkspaces([test()->workspace->id]);
}

it('briefs new content for a client', function () {
    $this->actingAs($this->manager);

    Livewire::test(CreateContentItem::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'title' => 'Festive offer carousel',
            'format' => 'carousel',
            'platforms' => ['instagram', 'facebook'],
            'brief' => 'Five slides on the festive rate.',
            'planned_publish_on' => '2026-12-24',
            'assigned_to_user_id' => $this->designer->id,
            'requires_client_approval' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ContentItem::query()->sole())
        ->stage->toBe(ContentStage::Briefed)
        ->platforms->toBe(['instagram', 'facebook'])
        ->assigned_to_user_id->toBe($this->designer->id)
        ->created_by_user_id->toBe($this->manager->id);
});

it('runs the workflow from the record page', function () {
    $asset = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id]);
    $item = ContentItem::factory()->create(['workspace_id' => $this->workspace->id, 'requires_client_approval' => false]);
    $this->actingAs($this->manager);

    Livewire::test(ViewContentItem::class, ['record' => $item->getRouteKey()])
        ->assertActionHidden('submit')
        ->callAction('startProduction')
        ->callAction('submit', data: ['body' => 'Rates from 8.35%', 'asset_ids' => [$asset->id], 'notes' => 'First cut'])
        ->assertActionHidden('approveForClient')
        ->callAction('approveInternally', data: ['comment' => 'Good to go']);

    expect($item->fresh())->stage->toBe(ContentStage::Approved)->current_version->toBe(1)->asset_ids->toBe([$asset->id]);
});

it('opens AI-suggested copy in the submission form, saving nothing until the member submits it', function () {
    aiAnswers(new AiReply('Festive rates from 8.35%.', 'claude-opus-5-5', 500, 10));
    switchOnAiDrafting();
    $item = ContentItem::factory()->stage(ContentStage::InProduction)->create(['workspace_id' => $this->workspace->id, 'brief' => 'Festive rate post', 'body' => null]);
    $this->actingAs($this->manager);

    $page = Livewire::test(ViewContentItem::class, ['record' => $item->getRouteKey()])
        ->callAction('suggestCopy', data: ['guidance' => 'Mention the rate'])
        ->assertActionMounted('submit')
        ->assertSchemaStateSet(['body' => 'Festive rates from 8.35%.', 'notes' => 'Started from copy suggested by AI.'])
        ->assertMountedActionModalSee('Suggested by AI: read and edit it before submitting.');

    expect($item->fresh())->body->toBeNull()->current_version->toBe(0);

    $page->fillForm(['body' => 'Festive rates from 8.35%. Apply today.'])->callMountedAction()->assertHasNoFormErrors();

    expect($item->fresh())->stage->toBe(ContentStage::InternalReview)->body->toBe('Festive rates from 8.35%. Apply today.')
        ->and($item->versions()->sole())->notes->toBe('Started from copy suggested by AI.');
});

it('offers AI copy only where it applies, and says why a suggestion failed', function () {
    $item = ContentItem::factory()->stage(ContentStage::InProduction)->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);
    $page = fn () => Livewire::test(ViewContentItem::class, ['record' => $item->getRouteKey()]);

    $page()->assertActionHidden('suggestCopy');

    switchOnAiDrafting();
    aiAnswers(new AiDraftFailed('The AI service is busy. Try again in a minute.', AiOutcome::Busy));

    $page()->assertActionVisible('suggestCopy')
        ->callAction('suggestCopy')
        ->assertNotified('No suggestion')
        ->assertActionMounted('suggestCopy');

    $item->update(['stage' => ContentStage::InternalReview]);
    $page()->assertActionHidden('suggestCopy');

    $item->update(['stage' => ContentStage::InProduction]);
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $page()->assertActionHidden('suggestCopy');
});

it('opens the AI\'s ideas to be changed or dropped, and keeps the rest as ideas', function () {
    aiAnswers(new AiReply(json_encode(['ideas' => [
        ['title' => 'EMI explained', 'format' => 'reel', 'platforms' => ['instagram'], 'objective' => 'Show how an EMI is made up.'],
        ['title' => 'Loan myths', 'format' => 'carousel', 'platforms' => [], 'objective' => 'Correct three myths.'],
    ]]), 'claude-opus-5-5', 800, 400));
    switchOnAiAnalysis();
    $this->actingAs($this->manager);

    $page = Livewire::test(ListContentItems::class)
        ->callAction('suggestIdeas', data: ['workspace_id' => $this->workspace->id, 'platforms' => ['instagram'], 'count' => 2, 'guidance' => 'First-time buyers'])
        ->assertActionMounted('keepIdeas')
        ->assertMountedActionModalSee('Suggested by AI.');

    expect(ContentItem::query()->count())->toBe(0);

    $ideas = array_slice($page->instance()->mountedActions[0]['data']['ideas'], 0, 1, true);
    $ideas[array_key_first($ideas)]['title'] = 'EMI in 30 seconds';
    $page->set('mountedActions.0.data.ideas', $ideas)->callMountedAction()->assertHasNoFormErrors()->assertNotified('One idea kept');

    expect(ContentItem::query()->sole())
        ->title->toBe('EMI in 30 seconds')
        ->stage->toBe(ContentStage::Idea)
        ->workspace_id->toBe($this->workspace->id)
        ->objective->toBe('Show how an EMI is made up.')
        ->created_by_user_id->toBe($this->manager->id);
});

it('suggests ideas only to those who manage content, for their own clients, once AI analysis is on', function () {
    $ai = aiAnswers();
    switchOnAiDrafting();
    $this->actingAs($this->manager);

    Livewire::test(ListContentItems::class)->assertActionHidden('suggestIdeas');

    switchOnAiAnalysis();

    Livewire::test(ListContentItems::class)->assertActionVisible('suggestIdeas');
    TenantContext::restrictToWorkspaces([$this->workspace->id]);
    Livewire::test(ListContentItems::class)
        ->callAction('suggestIdeas', data: ['workspace_id' => $this->otherWorkspace->id, 'count' => 2])
        ->assertHasFormErrors(['workspace_id']);

    expect($ai->prompts)->toBe([]);

    TenantContext::restrictToWorkspaces(null);
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    Livewire::test(ListContentItems::class)->assertActionHidden('suggestIdeas');
});

it('shows a client only their content once it is in front of them, and lets them decide', function () {
    $inReview = ContentItem::factory()->stage(ContentStage::ClientReview)->create(['workspace_id' => $this->workspace->id, 'current_version' => 1]);
    $inProduction = ContentItem::factory()->stage(ContentStage::InProduction)->create(['workspace_id' => $this->workspace->id]);
    $otherClients = ContentItem::factory()->stage(ContentStage::ClientReview)->create(['workspace_id' => $this->otherWorkspace->id]);
    $inReview->reviews()->create(['organization_id' => $this->organization->id, 'version_number' => 1, 'stage' => ReviewStage::Internal, 'decision' => ReviewDecision::Approved, 'comment' => 'Internal: client is picky']);
    actingAsContentClient();

    Livewire::test(ListContentItems::class)
        ->assertCanSeeTableRecords([$inReview])
        ->assertCanNotSeeTableRecords([$inProduction, $otherClients]);
    $this->get(route('filament.admin.resources.content-items.view', ['record' => $inProduction]))->assertNotFound();

    Livewire::test(ReviewsRelationManager::class, ['ownerRecord' => $inReview, 'pageClass' => ViewContentItem::class])
        ->assertDontSee('Internal: client is picky');

    Livewire::test(ViewContentItem::class, ['record' => $inReview->getRouteKey()])
        ->assertActionHidden('approveInternally')
        ->assertActionHidden('archive')
        ->assertActionHidden('edit')
        ->callAction('requestChangesForClient', data: ['comment' => 'Use our new logo']);

    expect($inReview->fresh()->stage)->toBe(ContentStage::ChangesRequested)
        ->and($inReview->reviews()->where('stage', ReviewStage::Client)->sole()->comment)->toBe('Use our new logo');
});

it('puts content on the calendar day it is planned for', function () {
    ContentItem::factory()->create(['workspace_id' => $this->workspace->id, 'title' => 'Christmas reel', 'planned_publish_on' => now()->startOfMonth()->addDays(9)]);
    ContentItem::factory()->create(['workspace_id' => $this->workspace->id, 'title' => 'Undated idea', 'planned_publish_on' => null, 'stage' => ContentStage::Idea]);
    ContentItem::factory()->stage(ContentStage::Archived)->create(['workspace_id' => $this->workspace->id, 'title' => 'Dropped post', 'planned_publish_on' => now()->startOfMonth()]);
    $this->actingAs($this->manager);

    Livewire::test(ContentCalendar::class)
        ->assertSee('Christmas reel')
        ->assertSee('Undated idea')
        ->assertDontSee('Dropped post');
});

it('is hidden from organizations whose plan has no content studio', function () {
    $this->organization->update(['plan' => Plan::Business]);

    $this->actingAs(User::factory()->role(UserRole::Owner)->create())
        ->get(route('filament.admin.resources.content-items.index'))
        ->assertForbidden();
});

it('splits production into tasks that their assignees move along, out of the client\'s sight', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $item = ContentItem::factory()->stage(ContentStage::InProduction)->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    Livewire::test(TasksRelationManager::class, ['ownerRecord' => $item, 'pageClass' => ViewContentItem::class])
        ->callAction(TestAction::make('create')->table(), ['kind' => 'design', 'assignee_user_id' => $analyst->id, 'due_on' => now()->addDays(2)->toDateString()])
        ->assertHasNoFormErrors();
    $mine = $item->tasks()->sole();
    $someoneElses = ContentTask::factory()->create(['content_item_id' => $item->id, 'assignee_user_id' => $this->designer->id]);

    $this->actingAs($analyst);
    Livewire::test(TasksRelationManager::class, ['ownerRecord' => $item, 'pageClass' => ViewContentItem::class])
        ->assertActionHidden(TestAction::make('create')->table())
        ->assertActionHidden(TestAction::make('done')->table($someoneElses))
        ->callAction(TestAction::make('done')->table($mine));

    expect($mine->fresh()->status)->toBe(TaskStatus::Done)
        ->and($someoneElses->fresh()->status)->toBe(TaskStatus::ToDo);

    actingAsContentClient();
    expect(TasksRelationManager::canViewForRecord($item, ViewContentItem::class))->toBeFalse();
});
