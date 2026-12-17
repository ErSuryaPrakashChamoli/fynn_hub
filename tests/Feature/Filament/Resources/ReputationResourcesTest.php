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
use App\Jobs\ImportGoogleReviews;
use App\Models\GoogleConnection;
use App\Models\Membership;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiReply;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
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

it('reads a Google source\'s reviews from a location its Google account manages, chosen by members who manage integrations', function () {
    Bus::fake([ImportGoogleReviews::class]);
    Http::preventStrayRequests();
    $admin = User::factory()->role(UserRole::Admin)->create();
    $connection = GoogleConnection::factory()->create(['google_email' => 'reviews@agency.example', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);
    GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'ga-only@agency.example']);
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response(['accounts' => [['name' => 'accounts/111111111111111111111', 'accountName' => 'Anil Kumar']]]),
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(jsonFixture('google/gbp_locations')),
        'mybusiness.googleapis.com/*' => Http::response(['reviews' => []]),
    ]);

    Livewire::actingAs($this->manager)
        ->test(ManageReputationSources::class)
        ->assertActionHidden(TestAction::make('connectGoogle')->table($this->source));

    Livewire::actingAs($admin)
        ->test(ManageReputationSources::class)
        ->mountAction(TestAction::make('connectGoogle')->table($this->source))
        ->assertMountedActionModalSee('reviews@agency.example')
        ->assertMountedActionModalDontSee('ga-only@agency.example')
        ->fillForm(['google_connection_id' => $connection->id])
        ->assertFormFieldExists('gbp_location', fn ($field): bool => $field->getOptions() === [
            'accounts/111111111111111111111/locations/4444444444444444444' => 'Acme Lending, Nashik',
            'accounts/111111111111111111111/locations/2222222222222222222' => 'Acme Lending, Pune',
        ])
        ->fillForm(['gbp_location' => 'accounts/111111111111111111111/locations/2222222222222222222'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Reading reviews from Google')
        ->assertSee(['Acme Lending, Pune', 'Not read yet']);

    expect($this->source->fresh())
        ->google_connection_id->toBe($connection->id)
        ->gbp_location->toBe('accounts/111111111111111111111/locations/2222222222222222222')
        ->gbp_location_title->toBe('Acme Lending, Pune');
    Bus::assertDispatched(ImportGoogleReviews::class, fn (ImportGoogleReviews $job): bool => $job->sourceId === $this->source->id);
});

it('says why the Google locations could not be listed', function () {
    Http::preventStrayRequests();
    $connection = GoogleConnection::factory()->create(['access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);
    Http::fake(['mybusinessaccountmanagement.googleapis.com/*' => Http::response(googleApiError(429, 'RESOURCE_EXHAUSTED', 'Quota exceeded with limit 0.'), 429)]);

    Livewire::actingAs(User::factory()->role(UserRole::Admin)->create())
        ->test(ManageReputationSources::class)
        ->mountAction(TestAction::make('connectGoogle')->table($this->source))
        ->fillForm(['google_connection_id' => $connection->id])
        ->assertMountedActionModalSee('Google Business Profile did not list the accounts: Quota exceeded with limit 0.');
});

it('says why a Google location was not connected', function () {
    Bus::fake([ImportGoogleReviews::class]);
    Http::preventStrayRequests();
    $connection = GoogleConnection::factory()->create(['google_email' => 'reviews@agency.example', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response(['accounts' => [['name' => 'accounts/111111111111111111111']]]),
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(jsonFixture('google/gbp_locations')),
        'mybusiness.googleapis.com/*' => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403),
    ]);

    Livewire::actingAs(User::factory()->role(UserRole::Admin)->create())
        ->test(ManageReputationSources::class)
        ->mountAction(TestAction::make('connectGoogle')->table($this->source))
        ->fillForm(['google_connection_id' => $connection->id, 'gbp_location' => 'accounts/111111111111111111111/locations/2222222222222222222'])
        ->callMountedAction()
        ->assertNotified(Notification::make()->title('Not saved')->body('The Google account reviews@agency.example cannot manage the Business Profile location accounts/111111111111111111111/locations/2222222222222222222 (The caller does not have permission). Make it a manager of the profile in Google Business Profile; Google must also have approved FLI\'s access to the Business Profile APIs.')->danger());

    expect($this->source->fresh()->importsGoogleReviews())->toBeFalse();
    Bus::assertNotDispatched(ImportGoogleReviews::class);
});

it('reads a connected source\'s reviews again on request and stops reading them, only for Google sources', function () {
    Bus::fake([ImportGoogleReviews::class]);
    $this->source->forceFill(['google_connection_id' => GoogleConnection::factory()->create()->id, 'gbp_location' => 'accounts/1/locations/2', 'gbp_location_title' => 'Acme Lending, Pune', 'gbp_last_error' => 'Google Business Profile could not answer now.'])->save();
    $facebook = ReputationSource::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => ReputationPlatform::Facebook, 'name' => 'Acme Facebook']);
    $switchedOff = ReputationSource::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => ReputationPlatform::Google, 'name' => 'Old branch', 'is_active' => false, 'google_connection_id' => GoogleConnection::factory()->create()->id, 'gbp_location' => 'accounts/1/locations/3', 'gbp_imported_at' => '2026-12-16 03:30:00']);

    Livewire::actingAs(User::factory()->role(UserRole::Admin)->create())
        ->test(ManageReputationSources::class)
        ->assertSee('Google Business Profile could not answer now.')
        ->assertActionHidden(TestAction::make('connectGoogle')->table($facebook))
        ->assertActionHidden(TestAction::make('readGoogle')->table($facebook))
        ->assertActionHidden(TestAction::make('disconnectGoogle')->table($facebook))
        ->assertActionHidden(TestAction::make('connectGoogle')->table($switchedOff))
        ->assertActionHidden(TestAction::make('readGoogle')->table($switchedOff))
        ->assertSee(['accounts/1/locations/3', 'Last read 16 Dec 2026, 09:00']);

    Livewire::actingAs($this->manager)
        ->test(ManageReputationSources::class)
        ->callAction(TestAction::make('readGoogle')->table($this->source))
        ->assertNotified('Reading reviews from Google')
        ->callAction(TestAction::make('disconnectGoogle')->table($this->source))
        ->assertNotified('Reviews are no longer read from Google')
        ->assertActionHidden(TestAction::make('readGoogle')->table($this->source))
        ->assertActionHidden(TestAction::make('disconnectGoogle')->table($this->source));

    Bus::assertDispatched(ImportGoogleReviews::class, fn (ImportGoogleReviews $job): bool => $job->sourceId === $this->source->id);
    expect($this->source->fresh()->importsGoogleReviews())->toBeFalse();
});

it('posts an approved reply to a review read from Google', function () {
    Http::preventStrayRequests();
    $connection = GoogleConnection::factory()->create(['google_email' => 'reviews@agency.example', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);
    $this->source->forceFill(['google_connection_id' => $connection->id, 'gbp_location' => 'accounts/1/locations/2'])->save();
    $item = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'external_id' => 'AbFvOqm2', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Sorry, Ravi. We will call you today.']);
    $byHand = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'external_id' => null, 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']);
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['comment' => 'Sorry, Ravi. We will call you today.', 'reviewReplyState' => 'PENDING'])]);

    Livewire::actingAs($this->manager)
        ->test(ViewReputationItem::class, ['record' => $byHand->getRouteKey()])
        ->assertActionHidden('postToGoogle')
        ->assertActionVisible('responded');

    Livewire::actingAs($this->manager)
        ->test(ViewReputationItem::class, ['record' => $item->getRouteKey()])
        ->mountAction('postToGoogle')
        ->assertMountedActionModalSee(['reviews@agency.example', 'Sorry, Ravi. We will call you today.'])
        ->callMountedAction()
        ->assertNotified('Reply posted on Google');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/1/locations/2/reviews/AbFvOqm2/reply');
    expect($item->fresh())->status->toBe(ReputationStatus::Responded)->responded_by_user_id->toBe($this->manager->id);

    $drafted = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'external_id' => 'R10', 'status' => ReputationStatus::Drafted, 'reply_draft' => 'Thanks']);
    Livewire::actingAs($this->manager)->test(ViewReputationItem::class, ['record' => $drafted->getRouteKey()])->assertActionHidden('postToGoogle');

    $notReadFromGoogle = ReputationItem::factory()->create(['reputation_source_id' => ReputationSource::factory()->create(['workspace_id' => $this->workspace->id])->id, 'external_id' => 'R11', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']);
    Livewire::actingAs($this->manager)->test(ViewReputationItem::class, ['record' => $notReadFromGoogle->getRouteKey()])->assertActionHidden('postToGoogle')->assertActionVisible('responded');

    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $other = ReputationItem::factory()->create(['reputation_source_id' => $this->source->id, 'external_id' => 'R9', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']);
    Livewire::actingAs($analyst)->test(ViewReputationItem::class, ['record' => $other->getRouteKey()])->assertActionHidden('postToGoogle');
});
