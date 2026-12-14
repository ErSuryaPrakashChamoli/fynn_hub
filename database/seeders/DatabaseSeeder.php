<?php

namespace Database\Seeders;

use App\Services\Platform\OrganizationProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database: the first admin and FynnHub's
     * reference data (sources, products, LMS status mappings). Safe to run
     * again; existing rows are kept.
     */
    public function run(): void
    {
        $this->call(AdminUserSeeder::class);

        // FynnEdge's own catalogue goes into the default organization.
        TenantContext::run(app(OrganizationProvisioner::class)->ensureDefault(), fn () => $this->call([
            LeadSourceSeeder::class,
            LoanProductSeeder::class,
            LmsStatusMappingSeeder::class,
        ]));
    }
}
