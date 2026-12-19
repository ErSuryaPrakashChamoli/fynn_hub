<?php

namespace Database\Seeders\Demo;

use App\Enums\ServiceCategory;
use App\Models\Service;
use App\Services\Delivery\ServiceCatalogue;

/**
 * Clients → Services: what the agency sells, with usual fees.
 */
class ServiceCatalogueSeeder extends DemoModuleSeeder
{
    public function guide(): array
    {
        return ['Configuration → Service catalogue' => 'The standard catalogue with usual monthly fees'];
    }

    public function run(): void
    {
        app(ServiceCatalogue::class)->installStandard();

        foreach ([
            [ServiceCategory::SocialMediaManagement, 40000],
            [ServiceCategory::PaidAdvertising, 35000],
            [ServiceCategory::Seo, 30000],
            [ServiceCategory::ContentMarketing, 28000],
            [ServiceCategory::WebsiteMaintenance, 12000],
            [ServiceCategory::ReputationManagement, 15000],
        ] as [$category, $fee]) {
            Service::query()->where('category', $category)->update(['default_monthly_fee' => $fee]);
        }
    }
}
