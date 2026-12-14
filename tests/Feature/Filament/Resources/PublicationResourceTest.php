<?php

use App\Enums\ContentStage;
use App\Enums\Plan;
use App\Enums\PublicationStatus;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Enums\UserRole;
use App\Filament\Resources\ContentItems\Pages\ViewContentItem;
use App\Filament\Resources\ContentItems\RelationManagers\PublicationsRelationManager;
use App\Filament\Resources\Publications\Pages\ListPublications;
use App\Models\ContentItem;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['account_manager_user_id' => $this->manager->id]);
    $this->item = ContentItem::factory()->stage(ContentStage::Approved)->create(['workspace_id' => $this->workspace->id, 'current_version' => 1, 'body' => 'Home loan rates from 8.35%']);
    $this->linkedIn = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::LinkedIn, 'name' => 'Acme LinkedIn']);
    $this->x = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::X, 'name' => 'Acme X']);
});

it('schedules approved content on every account of the client, at the time entered in the organization\'s timezone', function () {
    Repeater::fake();
    $day = now()->addDays(3)->format('Y-m-d');

    Livewire::actingAs($this->manager)
        ->test(ViewContentItem::class, ['record' => $this->item->getRouteKey()])
        ->assertActionVisible('schedule')
        ->callAction('schedule', data: ['targets' => [
            ['social_account_id' => $this->linkedIn->id, 'scheduled_for' => "{$day} 10:00", 'body' => null, 'asset_ids' => [], 'link_url' => null],
            ['social_account_id' => $this->x->id, 'scheduled_for' => "{$day} 18:30", 'body' => 'Rates from 8.35%', 'asset_ids' => [], 'link_url' => 'https://fynnedge.com'],
        ]])
        ->assertHasNoFormErrors()
        ->assertNotified('2 posts scheduled');

    expect(Publication::query()->orderBy('id')->get()->map(fn (Publication $publication): array => [$publication->social_account_id, $publication->scheduled_for->utc()->format('Y-m-d H:i'), $publication->payload['text']])->all())
        ->toBe([
            [$this->linkedIn->id, Carbon::parse("{$day} 04:30")->format('Y-m-d H:i'), 'Home loan rates from 8.35%'],
            [$this->x->id, Carbon::parse("{$day} 13:00")->format('Y-m-d H:i'), 'Rates from 8.35%'],
        ]);
});

it('proposes the client\'s active accounts that do not have this version yet', function () {
    Publication::factory()->create(['content_item_id' => $this->item->id, 'workspace_id' => $this->workspace->id, 'social_account_id' => $this->x->id]);
    SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'status' => SocialAccountStatus::Disabled]);
    SocialAccount::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(ViewContentItem::class, ['record' => $this->item->getRouteKey()])
        ->mountAction('schedule')
        ->assertActionDataSet(function (array $state): void {
            expect(array_map(intval(...), array_column($state['targets'], 'social_account_id')))->toBe([$this->linkedIn->id]);
        });
});

it('schedules nothing when one of the posts cannot go out', function () {
    Repeater::fake();
    $at = now()->addDay()->format('Y-m-d H:i');

    Livewire::actingAs($this->manager)
        ->test(ViewContentItem::class, ['record' => $this->item->getRouteKey()])
        ->callAction('schedule', data: ['targets' => [
            ['social_account_id' => $this->linkedIn->id, 'scheduled_for' => $at, 'body' => null, 'asset_ids' => [], 'link_url' => null],
            ['social_account_id' => $this->x->id, 'scheduled_for' => $at, 'body' => str_repeat('a', 281), 'asset_ids' => [], 'link_url' => null],
        ]])
        ->assertNotified('Not saved');

    expect(Publication::query()->count())->toBe(0);
});

it('offers scheduling only on approved content, to members who manage social publishing', function (Closure $arrange, bool $visible) {
    $user = $arrange();

    Livewire::actingAs($user)
        ->test(ViewContentItem::class, ['record' => $this->item->getRouteKey()])
        ->{$visible ? 'assertActionVisible' : 'assertActionHidden'}('schedule');
})->with([
    'account manager' => [fn () => test()->manager, true],
    'analyst' => [fn () => User::factory()->role(UserRole::Analyst)->create(), false],
    'content not approved' => [function () {
        test()->item->update(['stage' => ContentStage::InternalReview]);

        return test()->manager;
    }, false],
]);

it('is closed to organizations whose plan has no social publishing', function () {
    $this->organization->update(['plan' => Plan::Business]);
    $owner = User::factory()->role(UserRole::Owner)->create();

    $this->actingAs($owner)->get(route('filament.admin.resources.publications.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('filament.admin.resources.social-accounts.index'))->assertForbidden();
});

it('lets the team confirm a post made by hand with its link, or cancel one not yet sent', function () {
    $awaiting = Publication::factory()->create(['content_item_id' => $this->item->id, 'workspace_id' => $this->workspace->id, 'social_account_id' => $this->linkedIn->id, 'status' => PublicationStatus::AwaitingConfirmation]);
    $scheduled = Publication::factory()->create(['content_item_id' => $this->item->id, 'workspace_id' => $this->workspace->id, 'social_account_id' => $this->x->id, 'status' => PublicationStatus::Scheduled]);

    Livewire::actingAs($this->manager)
        ->test(ListPublications::class)
        ->assertCanSeeTableRecords([$awaiting, $scheduled])
        ->assertActionHidden(TestAction::make('confirmPublished')->table($scheduled))
        ->callAction(TestAction::make('confirmPublished')->table($awaiting), ['url' => 'https://www.linkedin.com/feed/update/1'])
        ->callAction(TestAction::make('cancelPublication')->table($scheduled));

    expect($awaiting->fresh())->status->toBe(PublicationStatus::Published)->external_url->toBe('https://www.linkedin.com/feed/update/1')
        ->and($scheduled->fresh()->status)->toBe(PublicationStatus::Cancelled);
});

it('shows the posts to analysts without letting them change any', function () {
    $awaiting = Publication::factory()->create(['content_item_id' => $this->item->id, 'workspace_id' => $this->workspace->id, 'social_account_id' => $this->linkedIn->id, 'status' => PublicationStatus::AwaitingConfirmation]);

    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ListPublications::class)
        ->assertCanSeeTableRecords([$awaiting])
        ->assertActionHidden(TestAction::make('confirmPublished')->table($awaiting))
        ->assertActionHidden(TestAction::make('markFailed')->table($awaiting));
});

it('lists a content item\'s posts on it', function () {
    $post = Publication::factory()->create(['content_item_id' => $this->item->id, 'workspace_id' => $this->workspace->id, 'social_account_id' => $this->linkedIn->id]);
    $otherPost = Publication::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(PublicationsRelationManager::class, ['ownerRecord' => $this->item, 'pageClass' => ViewContentItem::class])
        ->assertCanSeeTableRecords([$post])
        ->assertCanNotSeeTableRecords([$otherPost]);
});
