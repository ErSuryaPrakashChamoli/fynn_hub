<?php

namespace App\Services\Website;

use App\Enums\ExperimentStatus;
use App\Enums\WebsiteEventType;
use App\Models\User;
use App\Models\WebsiteExperiment;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A/B experiments: checked when defined, changed only while drafts, then
 * started and stopped. Once started, visitors keep their variant, so the
 * variants and goal no longer change.
 */
class WebsiteExperiments
{
    public const string KeyPattern = '/^[a-z0-9][a-z0-9-]{1,63}$/';

    public const string VariantKeyPattern = '/^[a-z0-9][a-z0-9-]{0,31}$/';

    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<int|string, mixed>  $variants  [{key, label, weight}]
     *
     * @throws ValidationException
     */
    public static function check(string $key, array $variants, WebsiteEventType|string|null $goalEvent): void
    {
        $goal = $goalEvent instanceof WebsiteEventType ? $goalEvent : WebsiteEventType::tryFrom((string) $goalEvent);
        $keys = array_map(fn (mixed $variant): string => is_array($variant) ? trim((string) ($variant['key'] ?? '')) : '', array_values($variants));
        $weights = array_map(fn (mixed $variant): int => is_array($variant) ? (int) ($variant['weight'] ?? 0) : 0, array_values($variants));

        $problem = match (true) {
            preg_match(self::KeyPattern, $key) !== 1 => ['key', 'Use 2–64 lowercase letters, digits and hyphens, starting with a letter or digit.'],
            count($keys) < 2 || count($keys) > 5 => ['variants', 'An experiment needs 2 to 5 variants.'],
            count(array_filter($keys, fn (string $variantKey): bool => preg_match(self::VariantKeyPattern, $variantKey) === 1)) !== count($keys) => ['variants', 'Variant keys use up to 32 lowercase letters, digits and hyphens.'],
            count(array_unique($keys)) !== count($keys) => ['variants', 'Each variant needs its own key.'],
            min($weights) < 1 || array_sum($weights) !== 100 => ['variants', 'Variant weights must each be at least 1 and add up to 100.'],
            $goal === null || ! in_array($goal, WebsiteEventType::goals(), true) => ['goal_event', 'Choose what counts as a conversion.'],
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages([$problem[0] => $problem[1]]);
        }
    }

    public function start(WebsiteExperiment $experiment, User $actor): WebsiteExperiment
    {
        self::check($experiment->key, (array) $experiment->variants, $experiment->goal_event);

        return $this->transition($experiment, ExperimentStatus::Draft, ExperimentStatus::Running, $actor, 'website_experiment.started', ['started_at' => now()]);
    }

    public function stop(WebsiteExperiment $experiment, User $actor): WebsiteExperiment
    {
        return $this->transition($experiment, ExperimentStatus::Running, ExperimentStatus::Stopped, $actor, 'website_experiment.stopped', ['stopped_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function transition(WebsiteExperiment $experiment, ExperimentStatus $from, ExperimentStatus $to, User $actor, string $action, array $changes): WebsiteExperiment
    {
        return DB::transaction(function () use ($experiment, $from, $to, $actor, $action, $changes): WebsiteExperiment {
            $locked = WebsiteExperiment::query()->lockForUpdate()->findOrFail($experiment->getKey());

            if ($locked->status !== $from) {
                throw ValidationException::withMessages(['status' => "The experiment is {$locked->status->getLabel()}; only a {$from->getLabel()} one can be ".($to === ExperimentStatus::Running ? 'started.' : 'stopped.')]);
            }

            $locked->forceFill(['status' => $to, ...$changes])->save();
            $this->audit->log($action, "Experiment \"{$locked->name}\" ".($to === ExperimentStatus::Running ? 'started' : 'stopped'), $locked, user: $actor);

            return $locked;
        });
    }
}
