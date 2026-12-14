<?php

namespace App\Services\Content;

use App\Enums\AlertSeverity;
use App\Models\Asset;
use App\Services\Monitoring\AlertManager;

/**
 * Warns before assets' usage rights run out. One alert per organization
 * lists what expires within the notice period and what already expired;
 * it resolves itself once nothing is left to warn about. Expired assets
 * cannot be put into new content.
 */
class AssetRightsMonitor
{
    public const AlertKey = 'assets.rights_expiring';

    public function __construct(private AlertManager $alerts) {}

    /**
     * @return array{expiring: int, expired: int}
     */
    public function run(): array
    {
        $noticeDays = (int) config('fynnhub.assets.rights_notice_days');
        $assets = Asset::query()
            ->whereNull('archived_at')
            ->whereNotNull('rights_expire_on')
            ->whereDate('rights_expire_on', '<=', today()->addDays($noticeDays))
            ->whereDate('rights_expire_on', '>=', today()->subDays(30))
            ->orderBy('rights_expire_on')
            ->get(['id', 'title', 'rights_expire_on']);

        $expired = $assets->filter(fn (Asset $asset): bool => $asset->rightsExpired());
        $expiring = $assets->reject(fn (Asset $asset): bool => $asset->rightsExpired());

        if ($assets->isEmpty()) {
            $this->alerts->resolve(self::AlertKey, 'No asset rights expiring');

            return ['expiring' => 0, 'expired' => 0];
        }

        $lines = $assets->take(10)->map(fn (Asset $asset): string => "{$asset->title} ({$asset->rights_expire_on->format('d M Y')})")->implode('; ');

        $this->alerts->raise(
            self::AlertKey,
            AlertSeverity::Warning,
            "Asset usage rights: {$expiring->count()} expiring within {$noticeDays} days, {$expired->count()} expired",
            $lines.($assets->count() > 10 ? '; and '.($assets->count() - 10).' more.' : '.').' Renew the licences or archive the assets; expired assets cannot be used in new content.',
            context: ['asset_ids' => $assets->pluck('id')->all()],
        );

        return ['expiring' => $expiring->count(), 'expired' => $expired->count()];
    }
}
