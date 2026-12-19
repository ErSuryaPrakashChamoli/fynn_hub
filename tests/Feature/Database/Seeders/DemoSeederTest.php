<?php

use App\Enums\ContentStage;
use App\Enums\DistributionStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LmsMilestone;
use App\Enums\OperatingMode;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\IntegrationConnection;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Organization;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\DemoSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

/**
 * Seeds the demo with every disk faked, so no file is left behind.
 */
function seedDemo(): void
{
    foreach (array_keys(config('filesystems.disks')) as $disk) {
        Storage::fake($disk);
    }

    test()->seed(AdminUserSeeder::class);
    test()->artisan('db:seed', ['--class' => DemoSeeder::class])->assertSuccessful();
}

it('makes a working agency beside the real organization, and only once', function () {
    seedDemo();

    $demo = Organization::query()->where('slug', DemoSeeder::Slug)->sole();
    $administrator = User::query()->where('is_platform_admin', true)->sole();

    expect($demo)
        ->operating_mode->toBe(OperatingMode::Agency)
        ->settings->toHaveKey('demo_ready_at')
        ->and($administrator->memberships()->where('organization_id', $demo->getKey())->exists())->toBeTrue()
        ->and(Lead::query()->withoutGlobalScopes()->where('organization_id', '!=', $demo->getKey())->exists())->toBeFalse();

    TenantContext::run($demo, function (): void {
        expect(Workspace::query()->whereIn('slug', ['sunrise-home-loans', 'greenleaf-organics', 'urbannest-interiors'])->count())->toBe(3)
            ->and(Lead::query()->where('distribution_status', DistributionStatus::Delivered)->count())->toBeGreaterThan(50)
            ->and(Lead::query()->where('lms_milestone', LmsMilestone::Disbursed)->exists())->toBeTrue()
            ->and(ContentItem::query()->distinct()->pluck('stage')->all())->toContain(ContentStage::Idea, ContentStage::ClientReview, ContentStage::Approved)
            ->and(Invoice::query()->distinct()->pluck('status')->all())->toContain(InvoiceStatus::Draft, InvoiceStatus::Issued, InvoiceStatus::Paid);
    });

    $counts = fn (): array => collect(['users', 'organizations', 'leads', 'invoices', 'audit_logs'])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    $before = $counts();

    $this->artisan('db:seed', ['--class' => DemoSeeder::class])
        ->expectsOutputToContain('already there')
        ->assertSuccessful();

    expect($counts())->toBe($before);
});

it('leaves nothing that would contact anybody later', function () {
    seedDemo();

    TenantContext::run(Organization::query()->where('slug', DemoSeeder::Slug)->sole(), function (): void {
        expect(Campaign::query()->whereIn('status', ['scheduled', 'sending'])->exists())->toBeFalse()
            ->and(ReportSchedule::query()->where('is_active', true)->exists())->toBeFalse()
            ->and(IntegrationConnection::query()->where('is_enabled', true)->get()->every(fn (IntegrationConnection $connection): bool => $connection->provider->isSimulated()))->toBeTrue();

        foreach (['meta_connections', 'google_connections', 'ad_platform_connections', 'whatsapp_numbers', 'conversion_destinations'] as $table) {
            expect(DB::table($table)->where('is_active', true)->exists())->toBeFalse();
        }
    });

    expect(User::query()->where('is_platform_admin', false)->pluck('email')->every(fn (string $email): bool => str_ends_with($email, '.test')))->toBeTrue();
});

it('points to menu entries that exist', function () {
    $this->seed(AdminUserSeeder::class);
    $panel = Filament::getPanel('admin');
    $menu = collect([...$panel->getResources(), ...$panel->getPages()])
        ->map(fn (string $page): string => $page::getNavigationLabel())
        ->push('Clients');

    $named = collect(DemoSeeder::Modules)
        ->flatMap(fn (string $module): array => array_keys(app($module)->guide()))
        ->flatMap(fn (string $path): array => explode(', ', explode(' → ', $path)[1]));

    expect($named->diff($menu)->values()->all())->toBe([]);
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('db:seed', ['--class' => DemoSeeder::class, '--force' => true])
        ->expectsOutputToContain('not for production')
        ->assertSuccessful();

    expect(Organization::query()->where('slug', DemoSeeder::Slug)->exists())->toBeFalse();
});
