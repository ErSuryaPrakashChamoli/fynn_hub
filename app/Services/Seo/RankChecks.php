<?php

namespace App\Services\Seo;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Models\SeoCompetitorRanking;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Daily keyword positions from the rank-check provider, for the projects
 * where a member turned the checks on. Each run first reads back the
 * checks that are done, then sends the active keywords not checked yet
 * today: at the keyword's own location when it has one, else the
 * project's. The site's position and its competitors' come from the same
 * results. Checks are paid, so a keyword is sent at most once a day and
 * an organization's keywords up to `fynnhub.seo.rank_daily_keywords` a
 * day. Imported positions are kept next to the checked ones.
 */
class RankChecks
{
    public function __construct(private Container $container, private AlertManager $alerts, private AuditLogger $audit) {}

    public function isAvailable(): bool
    {
        return $this->container->bound(RankProvider::class);
    }

    /**
     * Checks the project's keywords daily from now on, in the place and
     * language given.
     *
     * @throws ValidationException
     */
    public function enable(SeoProject $project, ?string $location, ?string $language, User $actor): SeoProject
    {
        if (! $this->isAvailable()) {
            throw ValidationException::withMessages(['rank_location' => 'Daily position checks are not set up on this FLI server: positions come from imports.']);
        }

        if (! $project->is_active) {
            throw ValidationException::withMessages(['rank_location' => 'This project is switched off.']);
        }

        $location = (string) preg_replace('/\s*,\s*/', ',', trim((string) $location));
        $language = trim((string) $language);
        $problems = array_filter([
            'rank_location' => preg_match("/^[\\pL\\pM0-9][\\pL\\pM0-9 .,'()-]{1,149}$/u", $location) === 1 ? null : 'Enter the place as the rank-check provider names it, such as India or Mumbai,Maharashtra,India.',
            'rank_language' => preg_match('/^[A-Za-z]{2,3}(-[A-Za-z]{2,4})?$/', $language) === 1 ? null : 'Enter the language code of the searches, such as en or hi.',
        ]);

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        $project->forceFill(['rank_location' => $location, 'rank_language' => $language, 'rank_last_error' => null])->save();
        $this->audit->log('seo_project.rank_checks_on', "Daily position checks of {$project->domain} in {$location} ({$language})", $project, user: $actor);

        return $project;
    }

    /**
     * Stops the checks; positions already checked stay, and checks still
     * waiting at the provider are not read.
     */
    public function disable(SeoProject $project, User $actor): void
    {
        $project->forceFill(['rank_location' => null, 'rank_language' => null, 'rank_last_error' => null])->save();
        $project->keywords()->whereNotNull('rank_task_id')->update(['rank_task_id' => null]);
        $this->alerts->resolve($this->alertKey($project), 'Daily position checks were stopped.');
        $this->audit->log('seo_project.rank_checks_off', "Daily position checks of {$project->domain} stopped", $project, user: $actor);
    }

    /**
     * Reads back the checks that are done, then sends today's.
     *
     * @return array{checked: int, sent: int, failed: int}
     */
    public function run(SeoProject $project): array
    {
        $result = ['checked' => 0, 'sent' => 0, 'failed' => 0];

        if (! $this->isAvailable() || ! $project->checksRankings() || ! $project->is_active) {
            return $result;
        }

        $provider = $this->container->make(RankProvider::class);

        try {
            $this->collect($provider, $project, $result);
            $this->send($provider, $project, $result);
        } catch (RankProviderException $exception) {
            $project->forceFill(['rank_last_error' => Str::limit($exception->getMessage(), 500, '')])->save();
            $this->alerts->raise(
                $this->alertKey($project),
                AlertSeverity::Warning,
                'Keyword positions were not checked',
                $project->name.': '.$exception->getMessage(),
                Integration::SeoData,
                ['seo_project' => $project->getKey()],
            );

            return $result;
        }

        $project->forceFill(['rank_last_error' => null])->save();
        $this->alerts->resolve($this->alertKey($project), 'Keyword positions were checked.');

        return $result;
    }

    /**
     * @param  array{checked: int, sent: int, failed: int}  $result
     */
    private function collect(RankProvider $provider, SeoProject $project, array &$result): void
    {
        $givenUp = CarbonImmutable::now()->subDays((int) config('fynnhub.seo.rank_task_days'));
        $waiting = $project->keywords()
            ->whereNotNull('rank_task_id')
            ->orderBy('rank_task_posted_at')
            ->orderBy('id')
            ->limit(max(1, (int) config('fynnhub.seo.rank_daily_keywords')))
            ->get();

        foreach ($waiting as $keyword) {
            $answer = $provider->result((string) $keyword->rank_task_id);

            if ($answer->waiting) {
                if ($keyword->rank_task_posted_at === null || $keyword->rank_task_posted_at->lessThan($givenUp)) {
                    $keyword->forceFill(['rank_task_id' => null, 'rank_last_error' => 'The rank-check provider did not finish the check within '.config('fynnhub.seo.rank_task_days').' days.'])->save();
                    $result['failed']++;
                }

                continue;
            }

            if (! $answer->ready) {
                $keyword->forceFill(['rank_task_id' => null, 'rank_last_error' => Str::limit((string) $answer->error, 300, '')])->save();
                $result['failed']++;

                continue;
            }

            $this->record($provider, $project, $keyword, $answer);
            $result['checked']++;
        }
    }

    /**
     * @param  array{checked: int, sent: int, failed: int}  $result
     */
    private function send(RankProvider $provider, SeoProject $project, array &$result): void
    {
        $today = CarbonImmutable::now(TenantContext::timezone())->startOfDay()->utc();
        $allowance = (int) config('fynnhub.seo.rank_daily_keywords') - SeoKeyword::query()->where('rank_task_posted_at', '>=', $today)->count();

        if ($allowance <= 0) {
            return;
        }

        $due = $project->keywords()
            ->where('is_active', true)
            ->whereNull('rank_task_id')
            ->where(fn ($query) => $query->whereNull('rank_task_posted_at')->orWhere('rank_task_posted_at', '<', $today))
            ->orderBy('rank_checked_at')
            ->orderBy('id')
            ->limit($allowance)
            ->get();

        if ($due->isEmpty()) {
            return;
        }

        $answers = $provider->submit($due->mapWithKeys(fn (SeoKeyword $keyword): array => [(string) $keyword->getKey() => [
            'keyword' => $keyword->keyword,
            'location' => filled($keyword->location) ? $keyword->location : (string) $project->rank_location,
            'language' => (string) $project->rank_language,
            'device' => $keyword->device,
        ]])->all());
        $now = now();

        foreach ($due as $keyword) {
            $answer = $answers[(string) $keyword->getKey()] ?? ['task_id' => null, 'error' => 'The rank-check provider did not say whether it took the check.'];
            $keyword->forceFill([
                'rank_task_id' => $answer['task_id'],
                'rank_task_posted_at' => $now,
                'rank_last_error' => $answer['task_id'] === null ? Str::limit((string) $answer['error'], 300, '') : null,
            ])->save();
            $answer['task_id'] === null ? $result['failed']++ : $result['sent']++;
        }
    }

    /**
     * Keeps the site's position and its competitors' for the day the
     * provider checked, in the organization's time zone.
     */
    private function record(RankProvider $provider, SeoProject $project, SeoKeyword $keyword, RankResult $answer): void
    {
        $day = CarbonImmutable::parse(($answer->checkedAt ?? CarbonImmutable::now())->setTimezone(TenantContext::timezone())->toDateString());
        $own = $answer->positionOf($project->domain);

        SeoRanking::query()->updateOrCreate(
            ['seo_keyword_id' => $keyword->getKey(), 'date' => $day, 'source' => $provider->source()],
            ['position' => $own['position'] ?? null, 'url' => $own['url'] ?? null],
        );

        foreach ($project->competitors as $competitor) {
            $found = $answer->positionOf($competitor->domain);

            SeoCompetitorRanking::query()->updateOrCreate(
                ['seo_competitor_id' => $competitor->getKey(), 'seo_keyword_id' => $keyword->getKey(), 'date' => $day],
                ['position' => $found['position'] ?? null, 'url' => $found['url'] ?? null],
            );
        }

        $keyword->forceFill(['rank_task_id' => null, 'rank_checked_at' => now(), 'rank_last_error' => null])->save();
    }

    private function alertKey(SeoProject $project): string
    {
        return 'seo.rank_checks.'.$project->getKey();
    }
}
