<?php

use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Enums\UserRole;
use App\Filament\Resources\SocialAccounts\Pages\CreateSocialAccount;
use App\Filament\Resources\SocialAccounts\Pages\EditSocialAccount;
use App\Filament\Resources\SocialAccounts\Pages\ListSocialAccounts;
use App\Models\GoogleConnection;
use App\Models\MetaPage;
use App\Models\Publication;
use App\Models\PublicationInsight;
use App\Models\SocialAccount;
use App\Models\SocialAccountInsight;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret']);
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create();
});

it('adds an account the team posts to by hand', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateSocialAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'linkedin', 'publisher' => 'manual', 'name' => 'Acme LinkedIn', 'handle' => 'acme', 'external_id' => 'https://www.linkedin.com/company/acme'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SocialAccount::query()->sole())
        ->workspace_id->toBe($this->workspace->id)
        ->platform->toBe(SocialPlatform::LinkedIn)
        ->publisher->toBe(PublisherKind::Manual)
        ->status->toBe(SocialAccountStatus::Active);
});

it('connects an Instagram account through the client\'s Meta Page and warns when it cannot post yet', function () {
    Http::fake([
        'graph.facebook.com/*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'scopes' => ['instagram_basic']]]),
        'graph.facebook.com/*' => Http::response(['id' => '1784']),
    ]);
    $page = MetaPage::factory()->create(['workspace_id' => $this->workspace->id, 'instagram_account_id' => '1784']);
    MetaPage::factory()->create(['workspace_id' => $this->workspace->id]);

    Livewire::actingAs($this->manager)
        ->test(CreateSocialAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'instagram', 'publisher' => 'meta_graph'])
        ->assertFormFieldExists('publisher', fn ($field): bool => array_keys($field->getOptions()) === ['manual', 'meta_graph'])
        ->assertFormFieldExists('meta_page_id', fn ($field): bool => array_keys($field->getOptions()) === [$page->id])
        ->fillForm(['meta_page_id' => $page->id, 'name' => 'Acme Instagram'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('Saved, but it cannot post automatically yet');

    expect(SocialAccount::query()->sole())
        ->external_id->toBe('1784')
        ->status->toBe(SocialAccountStatus::NeedsAttention);
});

it('offers automatic posting only for Facebook and Instagram', function (string $platform) {
    Livewire::actingAs($this->manager)
        ->test(CreateSocialAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => $platform])
        ->assertFormFieldExists('publisher', fn ($field): bool => array_keys($field->getOptions()) === ['manual']);
})->with(['linkedin', 'tiktok', 'threads', 'pinterest']);

it('adds a TikTok account posted by hand', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateSocialAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'tiktok', 'publisher' => 'manual', 'name' => 'Acme TikTok', 'handle' => 'acme'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SocialAccount::query()->sole())
        ->platform->toBe(SocialPlatform::TikTok)
        ->publisher->toBe(PublisherKind::Manual);
});

it('keeps the platform and client of an account fixed when editing it', function () {
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::X, 'name' => 'Old name']);

    Livewire::actingAs($this->manager)
        ->test(EditSocialAccount::class, ['record' => $account->getRouteKey()])
        ->fillForm(['name' => 'Acme on X', 'platform' => 'linkedin', 'daily_limit' => 5])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($account->fresh())->name->toBe('Acme on X')->platform->toBe(SocialPlatform::X)->daily_limit->toBe(5);
});

it('disables and enables an account, for members who manage social publishing only', function () {
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::LinkedIn]);

    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ListSocialAccounts::class)
        ->assertActionHidden(TestAction::make('disable')->table($account));

    Livewire::actingAs($this->manager)
        ->test(ListSocialAccounts::class)
        ->callAction(TestAction::make('disable')->table($account));
    expect($account->fresh()->status)->toBe(SocialAccountStatus::Disabled);

    Livewire::actingAs($this->manager)
        ->test(ListSocialAccounts::class)
        ->callAction(TestAction::make('enable')->table($account));
    expect($account->fresh()->status)->toBe(SocialAccountStatus::Active);
});

it('records an account\'s followers and shows its last 30 days', function () {
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::LinkedIn, 'name' => 'Acme LinkedIn']);
    $today = CarbonImmutable::today('Asia/Kolkata');
    SocialAccountInsight::factory()->create(['social_account_id' => $account->id, 'as_of' => $today->subDays(40)->toDateString(), 'followers' => 5200]);
    $post = Publication::factory()->published(now()->subDays(3))->create(['workspace_id' => $this->workspace->id, 'social_account_id' => $account->id]);
    PublicationInsight::factory()->create(['publication_id' => $post->id, 'reach' => 3100, 'likes' => 140, 'comments' => 10, 'shares' => 5, 'saves' => 5]);

    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ListSocialAccounts::class)
        ->assertActionHidden(TestAction::make('recordFollowers')->table($account))
        ->assertActionVisible(TestAction::make('insights')->table($account));

    Livewire::actingAs($this->manager)
        ->test(ListSocialAccounts::class)
        ->callAction(TestAction::make('recordFollowers')->table($account), ['as_of' => $today->toDateString(), 'followers' => 5450])
        ->assertNotified('Followers recorded');

    Livewire::actingAs($this->manager)
        ->test(ListSocialAccounts::class)
        ->assertTableColumnStateSet('latestInsight.followers', 5450, $account)
        ->mountAction(TestAction::make('insights')->table($account))
        ->assertMountedActionModalSee(['5,450', '+250 in 30 days', 'Entered from LinkedIn insights, '.$today->format('d M Y'), '3,100', '160', $post->contentItem->title]);
});

it('posts to a Google Business Profile location through a Google account, set up by members who manage integrations', function () {
    Http::preventStrayRequests();
    $admin = User::factory()->role(UserRole::Admin)->create();
    $connection = GoogleConnection::factory()->create(['google_email' => 'posts@agency.example', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);
    GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'ga-only@agency.example']);
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response(['accounts' => [['name' => 'accounts/111111111111111111111', 'accountName' => 'Anil Kumar']]]),
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(jsonFixture('google/gbp_locations')),
        'mybusiness.googleapis.com/*' => Http::response(['reviews' => []]),
    ]);

    Livewire::actingAs($this->manager)
        ->test(CreateSocialAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'google_business'])
        ->assertFormFieldExists('publisher', fn ($field): bool => array_keys($field->getOptions()) === ['manual']);

    Livewire::actingAs($admin)
        ->test(CreateSocialAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'google_business'])
        ->assertFormFieldExists('publisher', fn ($field): bool => array_keys($field->getOptions()) === ['manual', 'google_business_profile'])
        ->fillForm(['publisher' => 'google_business_profile', 'google_connection_id' => $connection->id])
        ->assertFormFieldExists('google_connection_id', fn ($field): bool => $field->getOptions() === [$connection->id => 'posts@agency.example'])
        ->assertFormFieldExists('google_location', fn ($field): bool => $field->getOptions() === [
            'accounts/111111111111111111111/locations/4444444444444444444' => 'Acme Lending, Nashik',
            'accounts/111111111111111111111/locations/2222222222222222222' => 'Acme Lending, Pune',
        ])
        ->fillForm(['google_location' => 'accounts/111111111111111111111/locations/2222222222222222222', 'name' => 'Acme Pune'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SocialAccount::query()->sole())
        ->publisher->toBe(PublisherKind::GoogleBusinessProfile)
        ->google_connection_id->toBe($connection->id)
        ->external_id->toBe('accounts/111111111111111111111/locations/2222222222222222222')
        ->status->toBe(SocialAccountStatus::Active);

    Livewire::actingAs($admin)
        ->test(EditSocialAccount::class, ['record' => SocialAccount::query()->sole()->getRouteKey()])
        ->assertFormFieldVisible('external_id')
        ->assertFormFieldDisabled('external_id')
        ->assertFormFieldExists('external_id', fn ($field): bool => $field->getLabel() === 'Location')
        ->assertFormSet(['external_id' => 'accounts/111111111111111111111/locations/2222222222222222222']);
});
