<?php

use App\Enums\Plan;
use App\Enums\ReputationKind;
use App\Enums\ReputationPlatform;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\ListeningTerms\ListeningTermResource;
use App\Filament\Resources\ListeningTerms\Pages\ManageListeningTerms;
use App\Filament\Resources\ReputationItems\Pages\ListReputationItems;
use App\Filament\Resources\ReputationItems\Pages\ViewReputationItem;
use App\Models\ListeningTerm;
use App\Models\Membership;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Platform\WorkspaceManager;
use App\Services\Reputation\Reputation;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->source = ReputationSource::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => ReputationPlatform::Listening, 'name' => 'Listening']);
});

it('tracks a client\'s term and a competitor\'s, matching what is already recorded', function () {
    ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'body' => 'Quick loan #AcmeLoans']);
    $page = fn () => Livewire::actingAs($this->manager)->test(ManageListeningTerms::class);

    $page()->callAction('track', ['workspace_id' => $this->workspace->id, 'term' => '#AcmeLoans'])
        ->assertHasNoActionErrors()
        ->assertNotified('Tracking #AcmeLoans');
    $page()->callAction('track', ['workspace_id' => $this->workspace->id, 'term' => '@rivalloans', 'competitor' => 'Rival Loans'])->assertHasNoActionErrors();
    $page()->callAction('track', ['workspace_id' => $this->workspace->id, 'term' => '#acmeloans'])->assertNotified('Not saved');
    $page()->callAction('track', ['workspace_id' => Workspace::factory()->create(['status' => 'archived'])->id, 'term' => '#elsewhere'])->assertHasActionErrors(['workspace_id']);

    expect(ListeningTerm::query()->orderBy('id')->get(['term', 'competitor', 'created_by_user_id'])->toArray())->toBe([
        ['term' => '#AcmeLoans', 'competitor' => null, 'created_by_user_id' => $this->manager->id],
        ['term' => '@rivalloans', 'competitor' => 'Rival Loans', 'created_by_user_id' => $this->manager->id],
    ])
        ->and(ListeningTerm::query()->where('term', '#AcmeLoans')->sole()->items()->count())->toBe(1);
});

it('says how many recorded reviews and mentions a new term was found in', function () {
    ReputationItem::factory()->count(2)->create(['reputation_source_id' => $this->source->id, 'body' => 'Quick loan #AcmeLoans']);

    Livewire::actingAs($this->manager)
        ->test(ManageListeningTerms::class)
        ->callAction('track', ['workspace_id' => $this->workspace->id, 'term' => '#acmeloans'])
        ->assertNotified(Notification::make()->title('Tracking #acmeloans')->body('Found in 2 reviews and mentions already recorded.')->success());
});

it('counts each term\'s mentions of the last 30 days and the negative ones', function () {
    $own = ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspace->id]);
    $rival = ListeningTerm::factory()->term('@rivalloans')->competitor('Rival Loans')->create(['workspace_id' => $this->workspace->id]);
    $mention = function (ListeningTerm $term, Sentiment $sentiment, int $daysAgo): void {
        $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'kind' => ReputationKind::Mention, 'rating' => null, 'sentiment' => $sentiment, 'published_at' => now()->subDays($daysAgo)]);
        $term->items()->attach($item->id, ['organization_id' => $item->organization_id]);
    };
    $mention($own, Sentiment::Positive, 2);
    $mention($own, Sentiment::Negative, 29);
    $mention($own, Sentiment::Negative, 31);
    $mention($rival, Sentiment::Positive, 1);

    Livewire::actingAs($this->manager)
        ->test(ManageListeningTerms::class)
        ->assertTableColumnStateSet('recent_count', 2, $own)
        ->assertTableColumnStateSet('recent_negative_count', 1, $own)
        ->assertTableColumnStateSet('recent_count', 1, $rival)
        ->assertTableColumnStateSet('recent_negative_count', 0, $rival)
        ->assertTableColumnStateSet('competitor', 'Rival Loans', $rival)
        ->filterTable('competitor', true)
        ->assertCanSeeTableRecords([$rival])
        ->assertCanNotSeeTableRecords([$own])
        ->filterTable('competitor', false)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$rival]);
});

it('pauses and resumes a term, and removes it without removing its mentions', function () {
    $term = ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspace->id]);
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'body' => '#acmeloans']);
    $term->items()->attach($item->id, ['organization_id' => $item->organization_id]);
    $page = fn () => Livewire::actingAs($this->manager)->test(ManageListeningTerms::class);

    $page()->assertActionHidden(TestAction::make('resume')->table($term))
        ->callAction(TestAction::make('pause')->table($term))
        ->assertNotified('Paused #acmeloans');

    expect($term->fresh()->is_active)->toBeFalse();

    $page()->assertActionHidden(TestAction::make('pause')->table($term))
        ->callAction(TestAction::make('resume')->table($term))
        ->assertNotified('Tracking #acmeloans again');
    $page()->callAction(TestAction::make('delete')->table($term->fresh()));

    expect(ListeningTerm::query()->exists())->toBeFalse()
        ->and($item->fresh())->not->toBeNull()
        ->and($item->terms()->exists())->toBeFalse();
});

it('lets analysts see tracked terms but not change them', function () {
    $term = ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspace->id]);
    $analyst = User::factory()->role(UserRole::Analyst)->create();

    Livewire::actingAs($analyst)
        ->test(ManageListeningTerms::class)
        ->assertCanSeeTableRecords([$term])
        ->assertActionHidden('track')
        ->assertActionHidden(TestAction::make('pause')->table($term))
        ->assertActionHidden(TestAction::make('delete')->table($term));
});

it('shows a member limited to some clients only their terms', function () {
    $other = Workspace::factory()->create();
    $ours = ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspace->id]);
    $theirs = ListeningTerm::factory()->term('#otherbrand')->create(['workspace_id' => $other->id]);
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($member);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ManageListeningTerms::class)
        ->assertCanSeeTableRecords([$ours])
        ->assertCanNotSeeTableRecords([$theirs])
        ->callAction('track', ['workspace_id' => $other->id, 'term' => '#sneaky'])
        ->assertHasActionErrors(['workspace_id']);

    Livewire::test(ListReputationItems::class)
        ->assertTableFilterExists('term', fn ($filter): bool => array_keys($filter->getOptions()) === [$ours->id]);
});

it('filters the inbox by tracked term and by whom a mention is about, showing both', function () {
    $own = ListeningTerm::factory()->term('#acmeloans')->create(['workspace_id' => $this->workspace->id]);
    ListeningTerm::factory()->term('@rivalloans')->competitor('Rival Loans')->create(['workspace_id' => $this->workspace->id]);
    $ours = app(Reputation::class)->record($this->source, ['body' => 'Fast and friendly #acmeloans', 'channel' => 'Instagram']);
    $rivals = app(Reputation::class)->record($this->source, ['body' => 'Slow @rivalloans']);
    $untracked = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);
    $page = fn () => Livewire::actingAs($this->manager)->test(ListReputationItems::class)->filterTable('status', [ReputationStatus::New->value, ReputationStatus::NotNeeded->value]);

    $page()->assertTableColumnStateSet('terms.term', ['#acmeloans'], $ours)
        ->assertTableColumnHasDescription('terms.term', 'About Rival Loans', $rivals)
        ->assertTableColumnHasDescription('source.name', 'Social listening tool (Instagram) · '.$this->workspace->name, $ours)
        ->filterTable('term', $own->id)
        ->assertCanSeeTableRecords([$ours])
        ->assertCanNotSeeTableRecords([$rivals, $untracked]);
    $page()->filterTable('competitor', true)->assertCanSeeTableRecords([$rivals])->assertCanNotSeeTableRecords([$ours, $untracked]);
    $page()->filterTable('competitor', false)->assertCanSeeTableRecords([$ours, $untracked])->assertCanNotSeeTableRecords([$rivals]);

    Livewire::actingAs($this->manager)
        ->test(ViewReputationItem::class, ['record' => $rivals->getRouteKey()])
        ->assertSee(['@rivalloans', 'About a competitor', 'Rival Loans', 'A mention of a competitor (Rival Loans).']);
});

it('is open to staff on plans with reviews and mentions', function () {
    $this->actingAs($this->manager)->get(ListeningTermResource::getUrl('index'))->assertOk();

    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs($this->manager)->get(ListeningTermResource::getUrl('index'))->assertForbidden();
});
