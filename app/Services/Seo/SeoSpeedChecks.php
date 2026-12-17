<?php

namespace App\Services\Seo;

use App\Enums\PageSpeedStrategy;
use App\Enums\SeoSpeedCheckStatus;
use App\Jobs\RunSeoSpeedCheck;
use App\Models\SeoProject;
use App\Models\SeoSpeedCheck;
use App\Models\User;
use App\Support\Security\OutboundUrlGuard;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Speed checks of a site's start page on mobile and desktop, run in the
 * background through Google PageSpeed Insights, each kept with when Google
 * ran it.
 */
class SeoSpeedChecks
{
    /**
     * Queue a check on both devices, unless one is already waiting.
     *
     * @return list<SeoSpeedCheck>
     *
     * @throws ValidationException
     */
    public function request(SeoProject $project, ?User $actor = null): array
    {
        if (($problem = OutboundUrlGuard::problem($project->start_url)) !== null) {
            throw ValidationException::withMessages(['start_url' => $problem]);
        }

        if ($project->speedChecks()->where('status', SeoSpeedCheckStatus::Queued)->where('created_at', '>', now()->subHour())->exists()) {
            throw ValidationException::withMessages(['speed' => 'A speed check of this site is already waiting.']);
        }

        return array_map(function (PageSpeedStrategy $strategy) use ($project, $actor): SeoSpeedCheck {
            $check = $project->speedChecks()->create([
                'workspace_id' => $project->workspace_id,
                'url' => $project->start_url,
                'strategy' => $strategy,
                'status' => SeoSpeedCheckStatus::Queued,
                'requested_by_user_id' => $actor?->getKey(),
            ]);

            RunSeoSpeedCheck::dispatch($check->getKey());

            return $check;
        }, PageSpeedStrategy::cases());
    }

    public function run(SeoSpeedCheck $check): void
    {
        if ($check->status !== SeoSpeedCheckStatus::Queued) {
            return;
        }

        $result = app(PageSpeedClient::class)->run($check->url, $check->strategy);

        if (! $result['ok']) {
            $check->forceFill(['status' => SeoSpeedCheckStatus::Failed, 'error' => mb_substr($result['error'], 0, 1000), 'checked_at' => now()])->save();

            return;
        }

        $checkedAt = $result['checked_at'] === null ? now() : CarbonImmutable::parse($result['checked_at'])->utc();
        $check->forceFill([...$result['figures'], 'status' => SeoSpeedCheckStatus::Completed, 'error' => null, 'checked_at' => $checkedAt])->save();
    }

    /**
     * Whether the site is due a scheduled check: nothing waiting and nothing
     * completed within the interval, so a failed check is tried again the
     * next day.
     */
    public function isDue(SeoProject $project): bool
    {
        return ! $project->speedChecks()
            ->whereIn('status', [SeoSpeedCheckStatus::Queued, SeoSpeedCheckStatus::Completed])
            ->where('created_at', '>', now()->subDays((int) config('fynnhub.seo.speed_check_every_days')))
            ->exists();
    }
}
