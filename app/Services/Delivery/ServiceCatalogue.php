<?php

namespace App\Services\Delivery;

use App\Enums\ServiceCategory;
use App\Models\Service;

/**
 * Fills an organization's catalogue with one service per category, with
 * suggested monthly deliverables and no prices, for the team to adjust.
 */
class ServiceCatalogue
{
    /**
     * @return int The number of services added (categories already in the
     *             catalogue are skipped).
     */
    public function installStandard(): int
    {
        $existing = Service::query()->pluck('category')->map(fn (ServiceCategory $category): string => $category->value)->all();
        $added = 0;

        foreach (ServiceCategory::cases() as $position => $category) {
            if (in_array($category->value, $existing, true) || Service::query()->where('name', $category->getLabel())->exists()) {
                continue;
            }

            Service::query()->create([
                'name' => $category->getLabel(),
                'category' => $category,
                'default_commitments' => $category->suggestedCommitments(),
                'is_active' => true,
                'sort_order' => $position + 1,
            ]);
            $added++;
        }

        return $added;
    }
}
