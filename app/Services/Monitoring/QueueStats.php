<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Queue depth and failures for the dashboard and the monitoring page.
 */
class QueueStats
{
    /**
     * Every queue FynnHub's jobs use (see config/horizon.php).
     *
     * @var list<string>
     */
    public const array Queues = ['intake', 'lms-inbound', 'meta', 'lms-outbound', 'website-outbound', 'default', 'sync', 'monitoring'];

    /**
     * Jobs waiting, delayed or running, per queue. Null when the queue
     * backend cannot be reached.
     *
     * @return array<string, int>|null
     */
    public function sizes(): ?array
    {
        try {
            return collect(self::Queues)
                ->mapWithKeys(fn (string $queue): array => [$queue => (int) Queue::size($queue)])
                ->all();
        } catch (Throwable) {
            return null;
        }
    }

    public function pending(): ?int
    {
        $sizes = $this->sizes();

        return $sizes === null ? null : array_sum($sizes);
    }

    public function failed(?int $sinceHours = null): int
    {
        return DB::table('failed_jobs')
            ->when($sinceHours !== null, fn ($query) => $query->where('failed_at', '>=', now()->subHours($sinceHours)))
            ->count();
    }
}
