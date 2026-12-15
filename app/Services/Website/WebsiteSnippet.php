<?php

namespace App\Services\Website;

use App\Enums\ExperimentStatus;
use App\Enums\Feature;
use App\Models\Website;
use App\Models\WebsiteExperiment;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;

/**
 * The snippet a website loads: the collector script with the site's
 * configuration, and the tag to paste into the site.
 */
class WebsiteSnippet
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * The site's script, or null when the site is unknown, inactive or may
     * not report events.
     */
    public function script(string $siteKey): ?string
    {
        $website = Website::query()->withoutGlobalScopes()->with('organization')->where('site_key', $siteKey)->first();

        if ($website === null || ! $website->is_active || ! $website->organization?->isActive()
            || ! $this->entitlements->allows(Feature::WebsiteAnalytics, $website->organization)) {
            return null;
        }

        $experiments = TenantContext::run($website->organization_id, fn () => $website->experiments()->where('status', ExperimentStatus::Running)->orderBy('id')->get());

        $config = [
            'site' => $website->site_key,
            'endpoint' => route('api.v1.collect.store'),
            'experiments' => $experiments->map(fn (WebsiteExperiment $experiment): array => [
                'key' => $experiment->key,
                'variants' => array_map(fn (array $variant): array => ['key' => (string) $variant['key'], 'weight' => (int) $variant['weight']], array_values((array) $experiment->variants)),
            ])->values()->all(),
        ];

        return str_replace(
            '__FLI_CONFIG__',
            (string) json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            (string) file_get_contents(resource_path('js/fli-collect.js')),
        );
    }

    /**
     * The tag to paste into every page of the site, in <head>.
     */
    public function tag(Website $website): string
    {
        return '<script src="'.e(route('api.v1.collect.script', ['siteKey' => $website->site_key])).'" async></script>';
    }
}
