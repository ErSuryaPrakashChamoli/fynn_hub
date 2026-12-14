<?php

namespace App\Services\Platform;

use App\Models\UsageCounter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Counts metered usage per organization and calendar month. Increments are a
 * single atomic upsert, so concurrent intake never loses a count.
 */
class UsageMeter
{
    public const string Leads = 'leads';

    public function increment(string $metric, int $by = 1, ?int $organizationId = null): void
    {
        $organizationId ??= TenantContext::id();

        if ($organizationId === null) {
            return;
        }

        $now = now();

        DB::table('usage_counters')->upsert(
            [[
                'organization_id' => $organizationId,
                'metric' => $metric,
                'period' => $now->format('Y-m'),
                'value' => $by,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['organization_id', 'metric', 'period'],
            ['value' => DB::raw('value + '.(int) $by), 'updated_at' => $now],
        );
    }

    public function current(string $metric, ?int $organizationId = null): int
    {
        $organizationId ??= TenantContext::id();

        return (int) UsageCounter::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('metric', $metric)
            ->where('period', now()->format('Y-m'))
            ->value('value');
    }
}
