<?php

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Enums\ImportStatus;
use App\Enums\LmsMilestone;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Pages\AdPerformance;
use App\Filament\Resources\AdAccounts\AdAccountResource;
use App\Filament\Resources\AdAccounts\Pages\CreateAdAccount;
use App\Filament\Resources\AdAccounts\Pages\EditAdAccount;
use App\Filament\Resources\AdAccounts\Pages\ViewAdAccount;
use App\Filament\Resources\AdSpendImports\Pages\CreateAdSpendImport;
use App\Filament\Resources\AdSpendImports\Pages\ViewAdSpendImport;
use App\Models\AdAccount;
use App\Models\AdPlatformConnection;
use App\Models\AdSpendImport;
use App\Models\AdSpendSnapshot;
use App\Models\AuditLog;
use App\Models\GoogleConnection;
use App\Models\Lead;
use App\Models\LeadSubmission;
use App\Models\MetaConnection;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Home Loans']);
});

it('sets up an ad account fed by spreadsheet imports', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'google', 'name' => 'Acme Google Ads', 'external_id' => '123-456-7890', 'currency' => 'INR', 'source' => 'import'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(AdAccount::query()->sole())
        ->platform->toBe(AdPlatform::Google)
        ->source->toBe(AdDataSource::Import)
        ->created_by_user_id->toBe($this->manager->id);
});

it('reads a Meta account\'s spend through the Marketing API only with a Meta Business token', function () {
    $connection = MetaConnection::factory()->create(['name' => 'Acme Business token']);

    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'google', 'name' => 'Acme', 'currency' => 'INR'])
        ->assertFormFieldExists('source', fn ($field): bool => array_keys($field->getOptions()) === ['import', 'google_ads_api'])
        ->fillForm(['platform' => 'linkedin'])
        ->assertFormFieldExists('source', fn ($field): bool => array_keys($field->getOptions()) === ['import', 'linkedin_api'])
        ->fillForm(['platform' => 'microsoft'])
        ->assertFormFieldExists('source', fn ($field): bool => array_keys($field->getOptions()) === ['import', 'microsoft_api'])
        ->fillForm(['platform' => 'tiktok'])
        ->assertFormFieldExists('source', fn ($field): bool => array_keys($field->getOptions()) === ['import'])
        ->fillForm(['platform' => 'meta', 'source' => 'meta_api', 'external_id' => ' act_99 '])
        ->assertFormFieldHidden('google_connection_id')
        ->assertFormFieldHidden('login_customer_id')
        ->assertFormFieldHidden('ad_platform_connection_id')
        ->call('create')
        ->assertHasFormErrors(['meta_connection_id' => 'required'])
        ->fillForm(['meta_connection_id' => $connection->id])
        ->call('create')
        ->assertHasNoFormErrors();

    $account = AdAccount::query()->sole();

    expect($account)->source->toBe(AdDataSource::MetaApi)->meta_connection_id->toBe($connection->id)->external_id->toBe('act_99');

    Livewire::actingAs($this->manager)
        ->test(ViewAdAccount::class, ['record' => $account->getRouteKey()])
        ->assertSee('Acme Business token')
        ->assertActionExists('syncSpend', fn ($action): bool => $action->getLabel() === 'Read spend from Meta');

    $account->update(['is_active' => false]);

    Livewire::actingAs($this->manager)
        ->test(ViewAdAccount::class, ['record' => $account->getRouteKey()])
        ->assertActionHidden('syncSpend');
});

it('keeps a Meta account read through its token when it is changed, and refuses an account ID already set up', function () {
    $connection = MetaConnection::factory()->create();
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => AdPlatform::Meta, 'name' => 'Acme Meta', 'external_id' => 'act_99', 'source' => AdDataSource::MetaApi, 'meta_connection_id' => $connection->id]);
    AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => AdPlatform::Meta, 'external_id' => 'act_100']);

    Livewire::actingAs($this->manager)
        ->test(EditAdAccount::class, ['record' => $account->getRouteKey()])
        ->fillForm(['external_id' => 'act_100'])
        ->call('save')
        ->assertHasFormErrors(['external_id' => 'This ad account is already set up.'])
        ->fillForm(['external_id' => 'act_99', 'name' => 'Acme Meta India'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($account->fresh())->name->toBe('Acme Meta India')->source->toBe(AdDataSource::MetaApi)->meta_connection_id->toBe($connection->id);
});

it('reads a Google Ads account\'s spend through a Google account connected with Google Ads access', function () {
    $ads = GoogleConnection::factory()->create(['google_email' => 'ads@agency.example']);
    AdAccount::factory()->create(['platform' => AdPlatform::LinkedIn, 'external_id' => '123-456-7890']);
    GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'analytics@agency.example']);
    GoogleConnection::factory()->inactive()->create(['google_email' => 'old@agency.example']);

    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'google', 'name' => 'Acme Google Ads', 'currency' => 'INR', 'source' => 'google_ads_api'])
        ->assertFormFieldExists('google_connection_id', fn ($field): bool => $field->getOptions() === [$ads->id => 'ads@agency.example'])
        ->assertFormFieldHidden('meta_connection_id')
        ->fillForm(['external_id' => '1234567890', 'google_connection_id' => $ads->id, 'login_customer_id' => '987-654-3210'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(AdAccount::query()->where('platform', AdPlatform::Google)->sole())
        ->source->toBe(AdDataSource::GoogleAdsApi)
        ->external_id->toBe('123-456-7890')
        ->google_connection_id->toBe($ads->id)
        ->login_customer_id->toBe('9876543210')
        ->meta_connection_id->toBeNull();
});

it('refuses a Google Ads account FLI could not read', function (array $fields, array $errors) {
    $ads = GoogleConnection::factory()->create();
    $analyticsOnly = GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create();
    AdAccount::factory()->create(['platform' => AdPlatform::Google, 'external_id' => '111-222-3333']);
    $fields = array_map(fn (mixed $value): mixed => match ($value) {
        'ADS' => $ads->id,
        'ANALYTICS_ONLY' => $analyticsOnly->id,
        default => $value,
    }, ['workspace_id' => $this->workspace->id, 'platform' => 'google', 'name' => 'Acme Google Ads', 'currency' => 'INR', 'source' => 'google_ads_api', 'external_id' => '123-456-7890', 'google_connection_id' => 'ADS', ...$fields]);

    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm($fields)
        ->call('create')
        ->assertHasFormErrors($errors);

    expect(AdAccount::query()->count())->toBe(1);
})->with([
    'no Google account' => [['google_connection_id' => null], ['google_connection_id' => 'required']],
    'a Google account without Google Ads access' => [['google_connection_id' => 'ANALYTICS_ONLY'], ['google_connection_id']],
    'no customer ID' => [['external_id' => null], ['external_id' => 'required']],
    'a customer ID too short' => [['external_id' => '123-456-789'], ['external_id' => 'The customer ID is the 10-digit number at the top of Google Ads, such as 123-456-7890.']],
    'a manager account ID too long' => [['login_customer_id' => '987-654-32100'], ['login_customer_id' => 'max']],
    'a manager account ID too short' => [['login_customer_id' => '98765'], ['login_customer_id' => 'The manager account ID is the 10-digit number of the manager account, such as 987-654-3210.']],
    'an account already set up' => [['external_id' => '1112223333'], ['external_id' => 'This ad account is already set up.']],
    'the Google Ads API for a LinkedIn account' => [['platform' => 'linkedin'], ['source']],
]);

it('reads a Google Ads account\'s spend on request and stops reading it when switched to imports', function () {
    $this->travelTo(now()->setDate(2026, 12, 17));
    $connection = GoogleConnection::factory()->create(['google_email' => 'ads@agency.example', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addDay()]);
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => AdPlatform::Google, 'name' => 'Acme Google Ads', 'external_id' => '123-456-7890', 'source' => AdDataSource::GoogleAdsApi, 'google_connection_id' => $connection->id, 'login_customer_id' => '9876543210']);
    Http::preventStrayRequests();
    Http::fake(['googleads.googleapis.com/*' => fn (Request $request) => Http::response(str_contains((string) $request['query'], 'FROM customer') ? jsonFixture('google/ads_customer') : jsonFixture('google/ads_ad_group_ads_page_2'))]);

    Livewire::actingAs($this->manager)
        ->test(ViewAdAccount::class, ['record' => $account->getRouteKey()])
        ->assertSee(['Google Ads API', 'ads@agency.example, manager account 9876543210'])
        ->assertActionExists('syncSpend', fn ($action): bool => $action->getLabel() === 'Read spend from Google Ads')
        ->callAction('syncSpend')
        ->assertNotified('1 campaign days read');

    expect(AdSpendSnapshot::query()->sole()->source)->toBe(AdDataSource::GoogleAdsApi);
    Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], "BETWEEN '2026-11-18' AND '2026-12-17'"));

    Livewire::actingAs($this->manager)
        ->test(EditAdAccount::class, ['record' => $account->getRouteKey()])
        ->fillForm(['source' => 'import'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($account->fresh())->source->toBe(AdDataSource::Import)->google_connection_id->toBeNull()->login_customer_id->toBeNull();

    Livewire::actingAs($this->manager)
        ->test(ViewAdAccount::class, ['record' => $account->getRouteKey()])
        ->assertActionHidden('syncSpend');
});

it('reads a LinkedIn account\'s spend through a connected LinkedIn member', function () {
    $member = AdPlatformConnection::factory()->create(['name' => 'Priya (LinkedIn)']);
    AdPlatformConnection::factory()->inactive()->create(['name' => 'Old member']);
    AdPlatformConnection::factory()->create(['name' => 'Signed out', 'access_token' => null]);
    AdPlatformConnection::factory()->create(['name' => 'Switched off', 'is_active' => false]);
    AdPlatformConnection::factory()->create(['name' => 'Microsoft user', 'platform' => AdPlatform::Microsoft]);
    AdAccount::factory()->create(['platform' => AdPlatform::Google, 'external_id' => '508123456']);

    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'linkedin', 'name' => 'Acme LinkedIn', 'currency' => 'INR', 'source' => 'linkedin_api'])
        ->assertFormFieldExists('ad_platform_connection_id', fn ($field): bool => $field->getOptions() === [$member->id => 'Priya (LinkedIn)'])
        ->assertFormFieldHidden('google_connection_id')
        ->assertFormFieldHidden('meta_connection_id')
        ->call('create')
        ->assertHasFormErrors(['ad_platform_connection_id' => 'required', 'external_id' => 'required'])
        ->fillForm(['external_id' => ' urn:li:sponsoredAccount:508123456 ', 'ad_platform_connection_id' => $member->id])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(AdAccount::query()->where('platform', AdPlatform::LinkedIn)->sole())
        ->source->toBe(AdDataSource::LinkedInApi)
        ->external_id->toBe('508123456')
        ->ad_platform_connection_id->toBe($member->id)
        ->google_connection_id->toBeNull()
        ->meta_connection_id->toBeNull();
});

it('refuses a LinkedIn account FLI could not read', function (array $fields, array $errors) {
    $member = AdPlatformConnection::factory()->create();
    AdAccount::factory()->create(['platform' => AdPlatform::LinkedIn, 'external_id' => '508000001']);
    $fields = array_map(fn (mixed $value): mixed => $value === 'MEMBER' ? $member->id : $value, ['workspace_id' => $this->workspace->id, 'platform' => 'linkedin', 'name' => 'Acme LinkedIn', 'currency' => 'INR', 'source' => 'linkedin_api', 'external_id' => '508123456', 'ad_platform_connection_id' => 'MEMBER', ...$fields]);

    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm($fields)
        ->call('create')
        ->assertHasFormErrors($errors);

    expect(AdAccount::query()->count())->toBe(1);
})->with([
    'no LinkedIn member' => [['ad_platform_connection_id' => null], ['ad_platform_connection_id' => 'required']],
    'an account ID with letters' => [['external_id' => 'act_508123456'], ['external_id' => 'The ad account ID is the number Campaign Manager shows next to the account name, such as 508123456.']],
    'a campaign URN' => [['external_id' => 'urn:li:sponsoredCampaign:508123456'], ['external_id' => 'The ad account ID is the number Campaign Manager shows next to the account name, such as 508123456.']],
    'an account already set up' => [['external_id' => 'urn:li:sponsoredAccount:508000001'], ['external_id' => 'This ad account is already set up.']],
    'the LinkedIn API for a Google account' => [['platform' => 'google'], ['source']],
]);

it('refuses a LinkedIn member FLI cannot read through, even when sent past the form\'s choices', function (array $member) {
    $connection = AdPlatformConnection::factory()->create($member);

    expect(fn () => AdAccountResource::sourceSettings(['source' => 'linkedin_api', 'external_id' => '508123456', 'ad_platform_connection_id' => $connection->id], AdPlatform::LinkedIn))
        ->toThrow(ValidationException::class, 'Choose a LinkedIn member connected under Integrations → Ad platform accounts.');
})->with([
    'switched off' => [['is_active' => false]],
    'without a token' => [['access_token' => null]],
    'a user of another platform' => [['platform' => AdPlatform::Microsoft]],
]);

it('forgets the LinkedIn member of an account moved to imports', function () {
    $connection = AdPlatformConnection::factory()->create();

    expect(AdAccountResource::sourceSettings(['source' => 'import', 'external_id' => '508123456', 'ad_platform_connection_id' => $connection->id], AdPlatform::LinkedIn))
        ->toMatchArray(['source' => AdDataSource::Import, 'external_id' => '508123456', 'ad_platform_connection_id' => null]);
});

it('refuses a LinkedIn member FLI can no longer use', function () {
    $member = AdPlatformConnection::factory()->create(['name' => 'Priya (LinkedIn)']);
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => AdPlatform::LinkedIn, 'external_id' => '508123456', 'source' => AdDataSource::LinkedInApi, 'ad_platform_connection_id' => $member->id]);
    $member->update(['is_active' => false, 'access_token' => null]);

    Livewire::actingAs($this->manager)
        ->test(EditAdAccount::class, ['record' => $account->getRouteKey()])
        ->fillForm(['name' => 'Acme LinkedIn India'])
        ->call('save')
        ->assertHasFormErrors(['ad_platform_connection_id']);

    expect($account->fresh()->name)->not->toBe('Acme LinkedIn India');
});

it('reads a LinkedIn account\'s spend on request', function () {
    $this->travelTo(now()->setDate(2026, 12, 17));
    $member = AdPlatformConnection::factory()->create(['name' => 'Priya (LinkedIn)']);
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => AdPlatform::LinkedIn, 'name' => 'Acme LinkedIn', 'external_id' => '508123456', 'source' => AdDataSource::LinkedInApi, 'ad_platform_connection_id' => $member->id]);
    Http::preventStrayRequests();
    Http::fake(['api.linkedin.com/*' => fn (Request $request) => Http::response(match (true) {
        str_contains($request->url(), '/adAnalytics') => jsonFixture('linkedin/ad_analytics'),
        str_contains($request->url(), '/adCampaigns') => jsonFixture('linkedin/ad_campaigns'),
        default => jsonFixture('linkedin/ad_account'),
    })]);

    Livewire::actingAs($this->manager)
        ->test(ViewAdAccount::class, ['record' => $account->getRouteKey()])
        ->assertSee(['LinkedIn Marketing API', 'Priya (LinkedIn)'])
        ->assertActionExists('syncSpend', fn ($action): bool => $action->getLabel() === 'Read spend from LinkedIn')
        ->callAction('syncSpend')
        ->assertNotified('3 campaign days read');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'dateRange=(start:(year:2026,month:11,day:18),end:(year:2026,month:12,day:17))'));
});

it('reads a Microsoft Advertising account\'s spend through a connected Microsoft Advertising user', function () {
    $user = AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha (Microsoft)']);
    AdPlatformConnection::factory()->create(['name' => 'Priya (LinkedIn)']);
    AdPlatformConnection::factory()->microsoft()->inactive()->create(['name' => 'Old user']);

    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'microsoft', 'name' => 'Acme Microsoft', 'currency' => 'INR', 'source' => 'microsoft_api'])
        ->assertFormFieldExists('ad_platform_connection_id', fn ($field): bool => $field->getLabel() === 'Microsoft Advertising user' && $field->getOptions() === [$user->id => 'Asha (Microsoft)'])
        ->assertFormFieldHidden('google_connection_id')
        ->assertFormFieldHidden('meta_connection_id')
        ->call('create')
        ->assertHasFormErrors(['ad_platform_connection_id' => 'required', 'external_id' => 'required'])
        ->fillForm(['external_id' => ' 180123456 ', 'ad_platform_connection_id' => $user->id])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(AdAccount::query()->sole())
        ->platform->toBe(AdPlatform::Microsoft)
        ->source->toBe(AdDataSource::MicrosoftApi)
        ->external_id->toBe('180123456')
        ->ad_platform_connection_id->toBe($user->id);
});

it('names the user field after the platform whose user is chosen', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm(['platform' => 'linkedin', 'source' => 'linkedin_api'])
        ->assertFormFieldExists('ad_platform_connection_id', fn ($field): bool => $field->getLabel() === 'LinkedIn member');
});

it('refuses a Microsoft Advertising account FLI could not read', function (array $fields, array $errors) {
    $user = AdPlatformConnection::factory()->microsoft()->create();
    AdAccount::factory()->create(['platform' => AdPlatform::Microsoft, 'external_id' => '180000001']);
    $fields = array_map(fn (mixed $value): mixed => $value === 'USER' ? $user->id : $value, ['workspace_id' => $this->workspace->id, 'platform' => 'microsoft', 'name' => 'Acme Microsoft', 'currency' => 'INR', 'source' => 'microsoft_api', 'external_id' => '180123456', 'ad_platform_connection_id' => 'USER', ...$fields]);

    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm($fields)
        ->call('create')
        ->assertHasFormErrors($errors);

    expect(AdAccount::query()->count())->toBe(1);
})->with([
    'no Microsoft Advertising user' => [['ad_platform_connection_id' => null], ['ad_platform_connection_id' => 'required']],
    'the account number' => [['external_id' => 'F123ABCD'], ['external_id' => 'The account ID is the number in the aid= part of the Microsoft Advertising address, such as 180123456 (not the account number, such as F123ABCD).']],
    'an account already set up' => [['external_id' => '180000001'], ['external_id' => 'This ad account is already set up.']],
    'the Microsoft Advertising API for a LinkedIn account' => [['platform' => 'linkedin'], ['source']],
]);

it('refuses a Microsoft Advertising user FLI cannot read through, even when sent past the form\'s choices', function (array $user) {
    $connection = AdPlatformConnection::factory()->microsoft()->create($user);

    expect(fn () => AdAccountResource::sourceSettings(['source' => 'microsoft_api', 'external_id' => '180123456', 'ad_platform_connection_id' => $connection->id], AdPlatform::Microsoft))
        ->toThrow(ValidationException::class, 'Choose a Microsoft Advertising user connected under Integrations → Ad platform accounts.');
})->with([
    'switched off' => [['is_active' => false]],
    'without a token' => [['access_token' => null]],
    'a LinkedIn member' => [['platform' => AdPlatform::LinkedIn]],
]);

it('reads a Microsoft Advertising account\'s spend on request', function () {
    $this->travelTo(now()->setDate(2026, 12, 17));
    Sleep::fake();
    config(['fynnhub.microsoft_ads.developer_token' => 'FLI0DEV0TOKEN']);
    $user = AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha (Microsoft)', 'external_user' => '151234567']);
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => AdPlatform::Microsoft, 'name' => 'Acme Microsoft', 'external_id' => '180123456', 'source' => AdDataSource::MicrosoftApi, 'ad_platform_connection_id' => $user->id]);
    Http::preventStrayRequests();
    Http::fake([
        'clientcenter.api.bingads.microsoft.com/*' => Http::response(jsonFixture('microsoft/accounts')),
        'reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/Submit' => Http::response(jsonFixture('microsoft/report_submitted')),
        'reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/Poll' => Http::response(['ReportRequestStatus' => ['Status' => 'Success', 'ReportDownloadUrl' => null]]),
    ]);

    Livewire::actingAs($this->manager)
        ->test(ViewAdAccount::class, ['record' => $account->getRouteKey()])
        ->assertSee(['Microsoft Advertising API', 'Asha (Microsoft)'])
        ->assertActionExists('syncSpend', fn ($action): bool => $action->getLabel() === 'Read spend from Microsoft Advertising')
        ->callAction('syncSpend')
        ->assertNotified('0 campaign days read');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/GenerateReport/Submit')
        && $request['ReportRequest']['Time']['CustomDateRangeStart'] === ['Day' => 18, 'Month' => 11, 'Year' => 2026]
        && $request['ReportRequest']['Time']['CustomDateRangeEnd'] === ['Day' => 17, 'Month' => 12, 'Year' => 2026]);
});

it('imports a spend export: upload, map the columns, import', function () {
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id]);
    $file = UploadedFile::fake()->createWithContent('meta-spend.csv', "Reporting starts,Campaign name,Campaign ID,Amount spent (INR),Impressions,Link clicks\n2026-12-01,Home loan leads,120001,\"1,500.00\",20000,300\n2026-12-01,,,,,\n");

    Livewire::actingAs($this->manager)
        ->test(CreateAdSpendImport::class)
        ->fillForm(['ad_account_id' => $account->id, 'file_path' => $file])
        ->call('create')
        ->assertHasNoFormErrors();

    $import = AdSpendImport::query()->sole();

    expect($import->column_map)->toMatchArray(['date' => 'Reporting starts', 'campaign_id' => 'Campaign ID', 'spend' => 'Amount spent (INR)']);

    Livewire::actingAs($this->manager)
        ->test(ViewAdSpendImport::class, ['record' => $import->getRouteKey()])
        ->callAction('start')
        ->assertHasNoActionErrors()
        ->assertSee('No campaign ID or name');

    expect($import->fresh())->status->toBe(ImportStatus::Completed)->imported_rows->toBe(1)->failed_rows->toBe(1)
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('1500.00');
});

it('shows cost per lead by campaign and exports it with an audit record', function () {
    $this->travelTo(now()->setDate(2026, 12, 14));
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme Meta']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $account->id, 'date' => '2026-12-02', 'campaign_id' => '120001', 'campaign_name' => 'Home loan leads', 'spend' => 3000]);
    $lead = Lead::factory()->create(['workspace_id' => $this->workspace->id, 'lms_milestone' => LmsMilestone::Qualified]);
    LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id])->attribution()->create(['lead_id' => $lead->id, 'campaign_id' => '120001']);

    Livewire::actingAs($this->manager)
        ->test(AdPerformance::class)
        ->fillForm(['from' => '2026-12-01', 'until' => '2026-12-14'])
        ->assertSee('Home loan leads')
        ->assertSee('3,000.00')
        ->callAction('export')
        ->assertFileDownloaded('fynnhub-cost-per-lead-2026-12-01-2026-12-14.csv');

    expect(AuditLog::query()->where('action', 'report.exported')->sole()->properties['report'])->toBe('cost_per_lead');
});

it('lets analysts see spend but not change accounts or import', function () {
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'source' => AdDataSource::MetaApi, 'meta_connection_id' => MetaConnection::factory()->create()->id]);
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    Http::fake();

    Livewire::actingAs($analyst)
        ->test(ViewAdAccount::class, ['record' => $account->getRouteKey()])
        ->assertActionHidden('syncSpend')
        ->assertActionHidden('importSpend')
        ->assertActionHidden('edit');

    $this->actingAs($analyst)->get(route('filament.admin.resources.ad-spend-imports.create'))->assertForbidden();
});

it('is closed to organizations whose plan has no ad spend reporting', function () {
    $this->organization->update(['plan' => Plan::Trial]);
    $owner = User::factory()->role(UserRole::Owner)->create();

    $this->actingAs($owner)->get(route('filament.admin.resources.ad-accounts.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('filament.admin.pages.cost-per-lead'))->assertForbidden();
});
