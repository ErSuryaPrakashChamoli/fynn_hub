<?php

use App\Models\LeadSource;
use App\Models\LmsStatusMapping;
use App\Models\LoanProduct;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(LazilyRefreshDatabase::class);

it('sets up a new installation, and keeps what is there when run again', function () {
    TenantContext::set(null);
    config(['app.admin.email' => 'head@fynnhub.test', 'app.admin.password' => 'configured-secret']);

    $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

    $organization = Organization::query()->where('slug', config('fynnhub.default_organization.slug'))->sole();
    expect(User::query()->sole()->memberships()->sole()->organization_id)->toBe($organization->id);

    $codes = fn (string $model, string $column): array => $model::query()->withoutGlobalScopes()->where('organization_id', $organization->id)->pluck($column)->all();
    expect($codes(Workspace::class, 'slug'))->toBe(['main'])
        ->and($codes(LeadSource::class, 'code'))->toContain('website', 'google_ads')
        ->and($codes(LoanProduct::class, 'code'))->toContain('unspecified', 'home_loan')
        ->and($codes(LmsStatusMapping::class, 'lms_value'))->not->toBeEmpty();

    $rows = fn (): array => collect(['organizations', 'users', 'memberships', 'workspaces', 'lead_sources', 'loan_products', 'lms_status_mappings'])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    $before = $rows();

    $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

    expect($rows())->toBe($before);
});
