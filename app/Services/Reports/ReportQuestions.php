<?php

namespace App\Services\Reports;

use App\Enums\ReportDimension;
use App\Enums\ReportMetric;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiDraftFailed;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns a member's question about leads into a custom report. The AI only
 * picks its settings from the lists a member picks from; a setting that is
 * not on them stops the answer instead of being left out, because a report
 * about other leads than those asked for would mislead. FLI works out
 * every figure, from the leads the member may see.
 */
class ReportQuestions
{
    public const string Purpose = 'report.question';

    /**
     * The answer's keys => the filters of a custom report.
     *
     * @var array<string, string>
     */
    private const array Filters = [
        'source_id' => 'sourceId',
        'product_id' => 'productId',
        'client_id' => 'workspaceId',
        'campaign_id' => 'campaignId',
        'platform' => 'channel',
        'team' => 'team',
    ];

    public function __construct(private AiAssistant $ai) {}

    /**
     * The settings of the report that answers a question.
     *
     * @param  array<string, array<int|string, string>>  $choices  filter key => value => name: what the member may narrow a report to
     * @return array{dimension: string, second_dimension: ?string, metrics: list<string>, filters: array<string, int|string>, startDate: string, endDate: string}
     *
     * @throws ValidationException
     */
    public function settings(string $question, array $choices, Organization $organization, User $actor): array
    {
        $question = mb_substr(trim($question), 0, 500);
        $today = CarbonImmutable::today(TenantContext::timezone());

        if ($question === '') {
            throw ValidationException::withMessages(['question' => 'Write your question first.']);
        }

        try {
            $answer = $this->ai->draftData(self::Purpose, ReportQuestionPrompt::for($question, $choices, $today), $organization, $actor);
        } catch (AiDraftFailed $failure) {
            throw ValidationException::withMessages(['question' => $failure->getMessage()]);
        }

        if (($answer['answerable'] ?? false) !== true) {
            throw ValidationException::withMessages(['question' => trim('A report cannot answer this. '.Str::limit(trim((string) ($answer['why_not'] ?? '')), 300))]);
        }

        return [...$this->grouping($answer), 'filters' => $this->filters($answer, $choices), ...$this->dates($answer, $today)];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array{dimension: string, second_dimension: ?string, metrics: list<string>}
     */
    private function grouping(array $answer): array
    {
        $first = $this->dimension($answer['dimension'] ?? null);
        $second = $this->dimension($answer['second_dimension'] ?? null);
        $chosen = array_map(fn (mixed $metric): string => mb_strtolower((string) $metric), (array) ($answer['metrics'] ?? []));
        $metrics = array_values(array_filter(ReportMetric::cases(), fn (ReportMetric $metric): bool => in_array($metric->value, $chosen, true)));

        if ($first === null || $metrics === []) {
            throw $this->unusable();
        }

        if ($second === $first || ($first->isTime() && $second?->isTime() === true)) {
            $second = null;
        }

        return ['dimension' => $first->value, 'second_dimension' => $second?->value, 'metrics' => array_column($metrics, 'value')];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, array<int|string, string>>  $choices
     * @return array<string, int|string>
     */
    private function filters(array $answer, array $choices): array
    {
        $filters = [];

        foreach (self::Filters as $key => $filter) {
            $value = $answer[$key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $listed = collect($choices[$filter] ?? [])->keys()->first(fn (int|string $choice): bool => mb_strtolower((string) $choice) === mb_strtolower((string) $value));

            $filters[$filter] = $listed ?? throw $this->unusable();
        }

        return $filters;
    }

    /**
     * Whole days up to today at the latest; the last 30 when the question
     * gives none.
     *
     * @param  array<string, mixed>  $answer
     * @return array{startDate: string, endDate: string}
     */
    private function dates(array $answer, CarbonImmutable $today): array
    {
        $from = $this->day($answer['start_date'] ?? null);
        $until = $this->day($answer['end_date'] ?? null);

        if ($until === null || $until->gt($today)) {
            $until = $today;
        }

        $from ??= $until->subDays(29);

        if ($from->gt($until)) {
            throw $this->unusable();
        }

        return ['startDate' => $from->toDateString(), 'endDate' => $until->toDateString()];
    }

    private function dimension(mixed $value): ?ReportDimension
    {
        return is_string($value) ? ReportDimension::tryFrom(mb_strtolower($value)) : null;
    }

    private function day(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1])
            ? CarbonImmutable::parse($value, TenantContext::timezone())
            : throw $this->unusable();
    }

    private function unusable(): ValidationException
    {
        return ValidationException::withMessages(['question' => 'The AI did not choose settings that fit your question. Ask it another way, or build the report yourself.']);
    }
}
