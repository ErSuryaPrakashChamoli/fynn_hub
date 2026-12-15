<?php

namespace App\Services\Marketing;

use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReviewStatus;
use App\Models\AudienceSegment;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who a segment reaches: the people behind the workspace's leads that match
 * its rules, each once, with their most recent matching lead (used for
 * merge fields). Leads a reviewer rejected as junk are never included.
 *
 * Rules (all optional, combined with AND):
 * - `sources`: lead source IDs; `channels`: lead channels; `products`: loan product IDs
 * - `min_milestone`: reached at least this step; `open_only`: no outcome yet
 * - `outcomes`: has one of these outcomes
 * - `received_within_days`: arrived in the last N days
 * - `min_quality_score`: 0–100; `cities`: any of these cities (case ignored)
 */
class AudienceResolver
{
    /**
     * Validate and tidy rules typed in the panel or sent by a caller.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function check(array $rules): array
    {
        $rules = array_filter($rules, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [] && $value !== false);

        $valid = Validator::make($rules, [
            'sources' => ['array', 'max:100'],
            'sources.*' => ['integer'],
            'channels' => ['array'],
            'channels.*' => [Rule::enum(LeadChannel::class)],
            'products' => ['array', 'max:100'],
            'products.*' => ['integer'],
            'min_milestone' => [Rule::enum(LmsMilestone::class)],
            'open_only' => ['boolean'],
            'outcomes' => ['array'],
            'outcomes.*' => [Rule::enum(LmsOutcome::class)],
            'received_within_days' => ['integer', 'min:1', 'max:3650'],
            'min_quality_score' => ['integer', 'min:0', 'max:100'],
            'cities' => ['array', 'max:50'],
            'cities.*' => ['string', 'max:100'],
        ])->after(function ($validator) use ($rules): void {
            if (($rules['open_only'] ?? false) && filled($rules['outcomes'] ?? null)) {
                $validator->errors()->add('outcomes', 'An audience cannot both have no outcome and have one of these outcomes.');
            }
        })->validate();

        return array_filter([
            'sources' => isset($valid['sources']) ? array_values(array_unique(array_map(intval(...), $valid['sources']))) : null,
            'channels' => isset($valid['channels']) ? array_values(array_unique(array_map(strval(...), $valid['channels']))) : null,
            'products' => isset($valid['products']) ? array_values(array_unique(array_map(intval(...), $valid['products']))) : null,
            'min_milestone' => isset($valid['min_milestone']) ? (string) $valid['min_milestone'] : null,
            'open_only' => isset($valid['open_only']) ? (bool) $valid['open_only'] : null,
            'outcomes' => isset($valid['outcomes']) ? array_values(array_unique(array_map(strval(...), $valid['outcomes']))) : null,
            'received_within_days' => isset($valid['received_within_days']) ? (int) $valid['received_within_days'] : null,
            'min_quality_score' => isset($valid['min_quality_score']) ? (int) $valid['min_quality_score'] : null,
            'cities' => isset($valid['cities']) ? array_values(array_unique(array_map(fn (string $city): string => mb_strtolower(trim($city)), $valid['cities']))) : null,
        ], fn (mixed $value): bool => $value !== null && $value !== [] && $value !== false);
    }

    /**
     * The rules in words, one line each.
     *
     * @param  array<string, mixed>  $rules
     * @return list<string>
     */
    public static function describe(array $rules): array
    {
        $names = fn (string $model, array $ids): string => $model::query()->whereKey($ids)->orderBy('name')->pluck('name')->implode(', ') ?: 'none that still exist';
        $labels = fn (string $enum, array $values): string => collect($values)->map(fn (string $value): string => $enum::tryFrom($value)?->getLabel() ?? $value)->implode(', ');

        return array_values(array_filter([
            isset($rules['sources']) ? 'Source: '.$names(LeadSource::class, $rules['sources']) : null,
            isset($rules['channels']) ? 'Channel: '.$labels(LeadChannel::class, $rules['channels']) : null,
            isset($rules['products']) ? 'Product: '.$names(LoanProduct::class, $rules['products']) : null,
            isset($rules['min_milestone']) ? 'Reached at least: '.LmsMilestone::from($rules['min_milestone'])->getLabel() : null,
            ($rules['open_only'] ?? false) ? 'Still open (no outcome yet)' : null,
            isset($rules['outcomes']) ? 'Outcome: '.$labels(LmsOutcome::class, $rules['outcomes']) : null,
            isset($rules['received_within_days']) ? "Enquired in the last {$rules['received_within_days']} days" : null,
            isset($rules['min_quality_score']) ? "Quality score at least {$rules['min_quality_score']}" : null,
            isset($rules['cities']) ? 'City: '.collect($rules['cities'])->map(fn (string $city): string => Str::title($city))->implode(', ') : null,
        ])) ?: ['Everyone with an enquiry'];
    }

    /**
     * The matching leads.
     *
     * @return Builder<Lead>
     */
    public function leads(AudienceSegment $segment): Builder
    {
        return $this->leadsIn($segment->workspace_id, $segment->rules ?? []);
    }

    /**
     * Whether one lead matches rules (workflow entry, exit and conditions).
     *
     * @param  array<string, mixed>  $rules
     */
    public function matches(Lead $lead, array $rules): bool
    {
        return $this->leadsIn($lead->workspace_id, $rules)->whereKey($lead->getKey())->exists();
    }

    /**
     * The workspace's leads that match rules.
     *
     * @param  array<string, mixed>  $rules
     * @return Builder<Lead>
     */
    public function leadsIn(int $workspaceId, array $rules): Builder
    {
        return Lead::query()
            ->where('workspace_id', $workspaceId)
            ->where(fn (Builder $query) => $query->whereNull('review_status')->orWhere('review_status', '!=', ReviewStatus::Rejected->value))
            ->when($rules['sources'] ?? null, fn (Builder $query, array $ids) => $query->whereIn('lead_source_id', $ids))
            ->when($rules['channels'] ?? null, fn (Builder $query, array $channels) => $query->whereIn('channel', $channels))
            ->when($rules['products'] ?? null, fn (Builder $query, array $ids) => $query->whereIn('loan_product_id', $ids))
            ->when($rules['min_milestone'] ?? null, fn (Builder $query, string $milestone) => $query->whereIn('lms_milestone', $this->milestonesFrom(LmsMilestone::from($milestone))))
            ->when($rules['open_only'] ?? false, fn (Builder $query) => $query->whereNull('lms_outcome'))
            ->when($rules['outcomes'] ?? null, fn (Builder $query, array $outcomes) => $query->whereIn('lms_outcome', $outcomes))
            ->when($rules['received_within_days'] ?? null, fn (Builder $query, int $days) => $query->where('received_at', '>=', now()->subDays($days)->utc()))
            ->when(isset($rules['min_quality_score']), fn (Builder $query) => $query->where('quality_score', '>=', (int) $rules['min_quality_score']))
            ->when($rules['cities'] ?? null, fn (Builder $query, array $cities) => $query->whereIn(DB::raw('lower(city)'), $cities));
    }

    /**
     * Each person once, with their latest matching lead.
     *
     * @return LazyCollection<int, array{contact_id: int, lead_id: int}>
     */
    public function recipients(AudienceSegment $segment): LazyCollection
    {
        return $this->leads($segment)
            ->toBase()
            ->selectRaw('contact_id, max(id) as lead_id')
            ->whereNotNull('contact_id')
            ->groupBy('contact_id')
            ->orderBy('contact_id')
            ->cursor()
            ->map(fn (object $row): array => ['contact_id' => (int) $row->contact_id, 'lead_id' => (int) $row->lead_id]);
    }

    public function count(AudienceSegment $segment): int
    {
        return (int) $this->leads($segment)->whereNotNull('contact_id')->distinct()->count('contact_id');
    }

    /**
     * @return list<string>
     */
    private function milestonesFrom(LmsMilestone $from): array
    {
        return array_values(array_map(
            fn (LmsMilestone $milestone): string => $milestone->value,
            array_filter(LmsMilestone::cases(), fn (LmsMilestone $milestone): bool => $milestone->rank() >= $from->rank()),
        ));
    }
}
