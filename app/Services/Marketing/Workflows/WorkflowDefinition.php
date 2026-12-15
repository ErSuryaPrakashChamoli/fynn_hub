<?php

namespace App\Services\Marketing\Workflows;

use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\Permission;
use App\Enums\WorkflowStepType;
use App\Enums\WorkflowTrigger;
use App\Models\Membership;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Marketing\AudienceResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checks and tidies a workflow's definition, and describes it in words.
 *
 * Steps, in order (at most `MaxSteps`):
 * - `wait`: `amount` and `unit` (minutes, hours, days), 5 minutes to 365 days;
 * - `send`: `message_template_id`, a template of the same client;
 * - `condition`: `rules` (audience rules for the lead), `then` and `else`,
 *   each `next`, `stop` or a later step's number (jumps only go forward, so
 *   every run ends);
 * - `notify`: `user_ids` (team members who can see the client's leads) and a
 *   `message`, shown in their notifications with a link to the lead.
 */
class WorkflowDefinition
{
    public const int MaxSteps = 20;

    /**
     * @var array<string, int>
     */
    public const array WaitUnits = ['minutes' => 1, 'hours' => 60, 'days' => 1440];

    /**
     * @param  array<string, mixed>  $data  trigger, trigger_value, entry_rules, exit_rules, steps
     * @return array{trigger: WorkflowTrigger, trigger_value: ?string, entry_rules: array<string, mixed>, exit_rules: array<string, mixed>, steps: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    public static function check(array $data, int $workspaceId): array
    {
        $trigger = $data['trigger'] instanceof WorkflowTrigger ? $data['trigger'] : WorkflowTrigger::tryFrom((string) ($data['trigger'] ?? ''));

        if ($trigger === null) {
            throw ValidationException::withMessages(['trigger' => 'Choose what starts the workflow.']);
        }

        $value = self::enumValue($data['trigger_value'] ?? null);
        $value = match ($trigger) {
            WorkflowTrigger::LeadReceived => null,
            WorkflowTrigger::MilestoneReached => LmsMilestone::tryFrom((string) $value)?->value
                ?? throw ValidationException::withMessages(['trigger_value' => 'Choose the step that starts the workflow.']),
            WorkflowTrigger::OutcomeRecorded => $value === null ? null : (LmsOutcome::tryFrom((string) $value)?->value
                ?? throw ValidationException::withMessages(['trigger_value' => 'Choose a known outcome.'])),
        };

        $steps = array_values((array) ($data['steps'] ?? []));

        if ($steps === []) {
            throw ValidationException::withMessages(['steps' => 'Add at least one step.']);
        }

        if (count($steps) > self::MaxSteps) {
            throw ValidationException::withMessages(['steps' => 'A workflow has at most '.self::MaxSteps.' steps.']);
        }

        return [
            'trigger' => $trigger,
            'trigger_value' => $value,
            'entry_rules' => AudienceResolver::check((array) ($data['entry_rules'] ?? [])),
            'exit_rules' => AudienceResolver::check((array) ($data['exit_rules'] ?? [])),
            'steps' => array_map(
                fn (int $index): array => self::step((array) $steps[$index], $index + 1, count($steps), $workspaceId),
                array_keys($steps),
            ),
        ];
    }

    /**
     * The step in words.
     *
     * @param  array<string, mixed>  $step
     */
    public static function describe(array $step): string
    {
        return match (WorkflowStepType::tryFrom((string) ($step['type'] ?? ''))) {
            WorkflowStepType::Wait => 'Wait '.$step['amount'].' '.Str::plural(Str::singular((string) $step['unit']), (int) $step['amount']),
            WorkflowStepType::Send => 'Send "'.(MessageTemplate::query()->whereKey($step['message_template_id'])->value('name') ?? 'a deleted template').'"',
            WorkflowStepType::Condition => 'If '.mb_lcfirst(implode('; ', AudienceResolver::describe((array) $step['rules']))).': '.self::target($step['then']).'; otherwise '.self::target($step['else']),
            WorkflowStepType::Notify => 'Notify '.(User::query()->whereKey($step['user_ids'])->orderBy('name')->pluck('name')->implode(', ') ?: 'nobody').': "'.Str::limit((string) $step['message'], 80).'"',
            null => 'Unknown step',
        };
    }

    /**
     * Team members a notify step may reach: active, allowed to see leads,
     * and able to see the client.
     *
     * @return Collection<int, User>
     */
    public static function notifiableMembers(int $workspaceId): Collection
    {
        return Membership::query()
            ->where('organization_id', TenantContext::id())
            ->where('is_active', true)
            ->with(['user', 'workspaces'])
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->user?->is_active !== false
                && $membership->role?->grants(Permission::ViewLeads) === true
                && ($membership->visibleWorkspaceIds() === null || in_array($workspaceId, $membership->visibleWorkspaceIds(), true)))
            ->map(fn (Membership $membership): ?User => $membership->user)
            ->filter()
            ->sortBy('name')
            ->values();
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    private static function step(array $step, int $position, int $count, int $workspaceId): array
    {
        $type = WorkflowStepType::tryFrom((string) self::enumValue($step['type'] ?? null));
        $fail = fn (string $message): ValidationException => ValidationException::withMessages(['steps' => "Step {$position}: {$message}"]);

        return match ($type) {
            WorkflowStepType::Wait => self::wait($step, $fail),
            WorkflowStepType::Send => self::send($step, $workspaceId, $fail),
            WorkflowStepType::Condition => [
                'type' => $type->value,
                'rules' => self::rules((array) ($step['rules'] ?? []), $fail),
                'then' => self::jump($step['then'] ?? null, $position, $count, $fail),
                'else' => self::jump($step['else'] ?? null, $position, $count, $fail),
            ],
            WorkflowStepType::Notify => self::notify($step, $workspaceId, $fail),
            null => throw $fail('unknown step.'),
        };
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  \Closure(string): ValidationException  $fail
     * @return array<string, mixed>
     */
    private static function wait(array $step, \Closure $fail): array
    {
        $unit = (string) ($step['unit'] ?? '');
        $amount = filter_var($step['amount'] ?? null, FILTER_VALIDATE_INT);

        if (! array_key_exists($unit, self::WaitUnits) || $amount === false || $amount < 1) {
            throw $fail('say how long to wait.');
        }

        $minutes = $amount * self::WaitUnits[$unit];

        if ($minutes < 5 || $minutes > 365 * 1440) {
            throw $fail('wait between 5 minutes and 365 days.');
        }

        return ['type' => WorkflowStepType::Wait->value, 'amount' => $amount, 'unit' => $unit];
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  \Closure(string): ValidationException  $fail
     * @return array<string, mixed>
     */
    private static function send(array $step, int $workspaceId, \Closure $fail): array
    {
        $templateId = filter_var($step['message_template_id'] ?? null, FILTER_VALIDATE_INT);

        if ($templateId === false || ! MessageTemplate::query()->whereKey($templateId)->where('workspace_id', $workspaceId)->exists()) {
            throw $fail('choose one of this client\'s message templates.');
        }

        return ['type' => WorkflowStepType::Send->value, 'message_template_id' => $templateId];
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  \Closure(string): ValidationException  $fail
     * @return array<string, mixed>
     */
    private static function notify(array $step, int $workspaceId, \Closure $fail): array
    {
        $ids = array_values(array_unique(array_map(intval(...), Arr::wrap($step['user_ids'] ?? []))));
        $message = trim((string) ($step['message'] ?? ''));
        $allowed = self::notifiableMembers($workspaceId)->modelKeys();

        if ($ids === [] || array_diff($ids, $allowed) !== []) {
            throw $fail('choose team members who can see this client\'s leads.');
        }

        if ($message === '' || mb_strlen($message) > 500) {
            throw $fail('write a message of up to 500 characters.');
        }

        return ['type' => WorkflowStepType::Notify->value, 'user_ids' => $ids, 'message' => $message];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  \Closure(string): ValidationException  $fail
     * @return array<string, mixed>
     */
    private static function rules(array $rules, \Closure $fail): array
    {
        try {
            $checked = AudienceResolver::check($rules);
        } catch (ValidationException $exception) {
            throw $fail(mb_lcfirst((string) collect($exception->errors())->flatten()->first()));
        }

        if ($checked === []) {
            throw $fail('set at least one rule to check.');
        }

        return $checked;
    }

    /**
     * @param  \Closure(string): ValidationException  $fail
     */
    private static function jump(mixed $target, int $position, int $count, \Closure $fail): string|int
    {
        if ($target === 'next' || $target === 'stop') {
            return $target;
        }

        $step = filter_var($target, FILTER_VALIDATE_INT);

        if ($step === false || $step <= $position || $step > $count) {
            throw $fail($position < $count
                ? 'a condition can go on to the next step, end, or jump forward to step '.($position + 1).($position + 1 < $count ? " to {$count}" : '').'.'
                : 'the last step can only continue (which ends the workflow) or end.');
        }

        return $step === $position + 1 ? 'next' : $step;
    }

    private static function target(string|int $target): string
    {
        return match ($target) {
            'next' => 'continue',
            'stop' => 'end',
            default => "go to step {$target}",
        };
    }

    private static function enumValue(mixed $value): ?string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : ($value === null || $value === '' ? null : (string) $value);
    }
}
