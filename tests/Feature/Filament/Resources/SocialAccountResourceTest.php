<?php

use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Enums\UserRole;
use App\Filament\Resources\SocialAccounts\Pages\CreateSocialAccount;
use App\Filament\Resources\SocialAccounts\Pages\EditSocialAccount;
use App\Filament\Resources\SocialAccounts\Pages\ListSocialAccounts;
use App\Models\MetaPage;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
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
