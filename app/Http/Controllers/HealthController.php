<?php

namespace App\Http\Controllers;

use App\Enums\HealthStatus;
use App\Enums\Integration;
use App\Models\IntegrationHealthCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells an outside uptime check whether everything FLI needs is working:
 * its database, its cache, the scheduler and the background jobs. FLI's
 * own alerts cannot tell when the scheduler that checks for them has
 * stopped. `/up` only says that this server answers.
 */
class HealthController extends Controller
{
    /**
     * The scheduler runs `fynnhub:monitor` every five minutes; after three
     * missed runs it counts as stopped.
     */
    public const int SilentMinutes = 15;

    public function __invoke(): JsonResponse
    {
        $failing = $this->failing();

        return response()->json(
            ['status' => $failing === [] ? 'ok' : 'failing', 'failing' => $failing],
            $failing === [] ? 200 : 503,
            ['Cache-Control' => 'no-store'],
        );
    }

    /**
     * @return list<string>
     */
    private function failing(): array
    {
        $failing = [];

        try {
            Cache::get('health');
        } catch (Throwable) {
            $failing[] = 'cache';
        }

        try {
            $check = IntegrationHealthCheck::latestFor(Integration::Queue);
        } catch (Throwable) {
            return ['database', ...$failing];
        }

        if ($check === null || $check->checked_at->lt(now()->subMinutes(self::SilentMinutes))) {
            return [...$failing, 'scheduler'];
        }

        return $check->status === HealthStatus::Down ? [...$failing, 'background jobs'] : $failing;
    }
}
