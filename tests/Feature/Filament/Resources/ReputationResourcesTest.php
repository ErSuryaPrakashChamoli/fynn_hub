<?php

use App\Enums\Plan;
use App\Enums\ReputationPlatform;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\ReputationItems\Pages\CreateReputationItem;
use App\Filament\Resources\ReputationItems\Pages\ListReputationItems;
use App\Filament\Resources\ReputationItems\Pages\ViewReputationItem;
use App\Filament\Resources\ReputationItems\ReputationItemResource;
use App\Filament\Resources\ReputationItems\Widgets\ReputationOverview;
use App\Filament\Resources\ReputationSources\Pages\ManageReputationSources;
use App\Models\Membership;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiReply;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->manager = User::factory()->role(UserRole::AccountManager)->create(['name' => 'Kavya Manager']);
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Home Loans']);
    $this->source = ReputationSource::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Pune branch']);
});

it('adds a client\'s review source once per platform and name, and imports its export', function () {
    Livewire::actingAs($this->manager)
        ->test(ManageReputationSources::class)
        ->callAction('create', ['workspace_id' => $this->workspace->id, 'platform' => ReputationPlatform::PlayStore->value, 'name' => 'Acme app'])
        ->assertHasNoActionErrors()
        ->callAction('create', ['workspace_id' => $this->workspace->id, 'platform' => ReputationPlatform::Google->value, 'name' => 'Pune branch'])
        ->assertHasActionErrors(['name']);

    expect(ReputationSource::query()->where('name', 'Acme app')->sole()->platform)->toBe(ReputationPlatform::PlayStore);

    $file = UploadedFile::fake()->createWithContent('reviews.csv', "Reviewer,Rating,Review,Date\nAsha,5,Quick and easy,2026-12-10\nRavi,1,Never called back,2026-12-11\n");

    Livewire::actingAs($this->manager)
        ->test(ManageReputationSources::class)
        ->callAction(TestAction::make('import')->table($this->source), data: ['file' => $file])
        ->assertHasNoActionErrors()
        ->assertNotified('2 imported');

    expect($this->source->items()->pluck('rating')->sort()->values()->all())->toBe([1, 5])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('adds a review by hand at the time entered in the organisation\'s calendar', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateReputationItem::class)
        ->fillForm(['reputation_source_id' => $this->source->id, 'rating' => 2, 'author_name' => 'Ravi K', 'body' => 'Nobody called back', 'published_at' => '2026-12-15 09:30'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(ReputationItemResource::getUrl('view', ['record' => ReputationItem::query()->sole()]));

    $item = ReputationItem::query()->sole();

    expect($item->published_at->equalTo(CarbonImmutable::parse('2026-12-15 09:30', 'Asia/Kolkata')))->toBeTrue()
        ->and($item->sentiment)->toBe(Sentiment::Negative)
        ->and($item->created_by_user_id)->toBe($this->manager->id);

    Livewire::actingAs($this->manager)
        ->test(CreateReputationItem::class)
        ->fillForm(['reputation_source_id' => $this->source->id, 'rating' => 2, 'author_name' => 'Ravi K', 'body' => 'Nobody called back', 'published_at' => '2026-12-15 09:30'])
        ->call('create')
        ->assertHasFormErrors(['body']);
});

it('takes a review from draft to an approved reply recorded as posted', function () {
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'body' => 'Nobody called back']);
    $page = fn () => Livewire::actingAs($this->manager)->test(ViewReputationItem::class, ['record' => $item->getRouteKey()]);

    $page()
        ->assertSee(['Nobody called back', 'From the rating'])
        ->assertActionHidden('approve')
        ->assertActionHidden('responded')
        ->callAction('assign', ['assigned_user_id' => $this->manager->id])
        ->callAction('draft', ['reply_draft' => 'Sorry, Ravi. We will call you today.'])
        ->assertNotified('Reply drafted');

    $page()->callAction('approve')->assertNotified('Reply approved');
    $page()->callAction('responded', ['reply' => 'Sorry, Ravi. We will call you today. – Acme', 'responded_at' => '2026-12-15 10:45'])
        ->assertNotified('Reply recorded');

    expect($item->fresh())
        ->status->toBe(ReputationStatus::Responded)
        ->assigned_user_id->toBe($this->manager->id)
        ->reply->toBe('Sorry, Ravi. We will call you today. – Acme')
        ->and($item->fresh()->responded_at->equalTo(CarbonImmutable::parse('2026-12-15 10:45', 'Asia/Kolkata')))->toBeTrue();
});

it('offers an AI suggestion only once AI drafting is on, and marks it until a member edits it', function () {
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'body' => 'Nobody called back']);
    $page = fn () => Livewire::actingAs($this->manager)->test(ViewReputationItem::class, ['record' => $item->getRouteKey()]);
    $ai = aiAnswers(new AiReply('Sorry for the wait. Our branch manager will call you today.', 'claude-opus-5-5', 600, 60));

    $page()->assertActionHidden('suggest');

    switchOnAiDrafting();

    $page()
        ->assertActionVisible('suggest')
        ->callAction('suggest', ['guidance' => 'Say the branch manager will call'])
        ->assertNotified('Reply suggested: read and edit it before approval');

    expect($item->fresh())->reply_draft->toBe('Sorry for the wait. Our branch manager will call you today.')->reply_draft_by_ai->toBeTrue()
        ->and($ai->prompts[0]->input)->toContain('The team\'s guidance for this reply: Say the branch manager will call');

    $page()->assertSee('Suggested by AI, not edited yet');
    $page()->callAction('draft', ['reply_draft' => 'Sorry for the wait, Ravi. Kavya from our branch will call you today.']);
    $page()->assertDontSee('Suggested by AI, not edited yet');

    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ViewReputationItem::class, ['record' => $item->getRouteKey()])
        ->assertActionHidden('suggest');
});

it('closes an item that needs no response, with the reason', function () {
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);

    Livewire::actingAs($this->manager)
        ->test(ViewReputationItem::class, ['record' => $item->getRouteKey()])
        ->callAction('close', ['closed_reason' => 'Posted by a competitor'])
        ->assertNotified('Closed');

    Livewire::actingAs($this->manager)
        ->test(ViewReputationItem::class, ['record' => $item->getRouteKey()])
        ->assertActionHidden('draft')
        ->assertActionVisible('reopen')
        ->assertSee('Posted by a competitor');
});

it('flags overdue responses in the list and the navigation', function () {
    $overdue = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'response_due_at' => now()->subHour()]);
    $due = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'response_due_at' => now()->addHours(5)]);
    $answered = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'status' => ReputationStatus::Responded, 'response_due_at' => now()->subDay()]);
    $this->actingAs($this->manager);

    Livewire::test(ListReputationItems::class)
        ->assertCanSeeTableRecords([$overdue, $due, $answered])
        ->filterTable('overdue')
        ->assertCanSeeTableRecords([$overdue])
        ->assertCanNotSeeTableRecords([$due, $answered]);

    expect(ReputationItemResource::getNavigationBadge())->toBe('1');

    Livewire::test(ReputationOverview::class)->assertSee(['Needs a response', '1 overdue']);
});

it('lets analysts read reviews but not answer them', function () {
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);
    $analyst = User::factory()->role(UserRole::Analyst)->create();

    Livewire::actingAs($analyst)
        ->test(ViewReputationItem::class, ['record' => $item->getRouteKey()])
        ->assertActionHidden('draft')
        ->assertActionHidden('assign')
        ->assertActionHidden('close');

    $this->actingAs($analyst)->get(ReputationItemResource::getUrl('create'))->assertForbidden();
});

it('shows a member limited to some clients only their reviews and sources', function () {
    $other = Workspace::factory()->create();
    $theirSource = ReputationSource::factory()->create(['workspace_id' => $other->id, 'name' => 'Other branch']);
    $theirs = ReputationItem::factory()->create(['reputation_source_id' => $theirSource->id]);
    $ours = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id]);
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($member);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ListReputationItems::class)->assertCanSeeTableRecords([$ours])->assertCanNotSeeTableRecords([$theirs]);
    Livewire::test(ManageReputationSources::class)->assertCanSeeTableRecords([$this->source])->assertCanNotSeeTableRecords([$theirSource]);

    Livewire::test(CreateReputationItem::class)
        ->fillForm(['reputation_source_id' => $theirSource->id, 'body' => 'Sneaky'])
        ->call('create')
        ->assertHasFormErrors(['reputation_source_id']);

    $this->get(ReputationItemResource::getUrl('view', ['record' => $theirs]))->assertNotFound();
});

it('is open to staff on plans with reviews and mentions, never to client users', function () {
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$this->workspace->id]);

    $this->actingAs($client)->get(ReputationItemResource::getUrl('index'))->assertForbidden();

    $this->organization->update(['plan' => Plan::Business]);
    $this->actingAs($this->manager)->get(ReputationItemResource::getUrl('index'))->assertOk();

    $this->organization->update(['plan' => Plan::Trial]);
    $this->actingAs($this->manager)->get(ReputationItemResource::getUrl('index'))->assertForbidden();
    $this->actingAs($this->manager)->get(route('filament.admin.resources.reputation-sources.index'))->assertForbidden();
});
