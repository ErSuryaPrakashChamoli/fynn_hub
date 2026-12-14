<?php

namespace Database\Seeders;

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
        $this->call([
            AdminUserSeeder::class,
            LeadSourceSeeder::class,
            LoanProductSeeder::class,
            LmsStatusMappingSeeder::class,
        ]);
    }
}
