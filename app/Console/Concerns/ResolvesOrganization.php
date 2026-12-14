<?php

namespace App\Console\Concerns;

use App\Models\Organization;
use RuntimeException;

/**
 * For commands that act for one organization: `--organization=<slug>`, or
 * the only organization when there is exactly one.
 */
trait ResolvesOrganization
{
    protected function organization(): Organization
    {
        $slug = $this->option('organization');

        if (is_string($slug) && $slug !== '') {
            return Organization::query()->where('slug', $slug)->first()
                ?? throw new RuntimeException("No organization with slug [{$slug}].");
        }

        $organizations = Organization::query()->limit(2)->get();

        if ($organizations->count() !== 1) {
            throw new RuntimeException('Pass --organization=<slug>: there is not exactly one organization.');
        }

        return $organizations->first();
    }
}
