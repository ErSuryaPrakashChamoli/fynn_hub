<?php

namespace App\Services\Marketing\Workflows;

use App\Enums\MessageChannel;
use App\Enums\WorkflowRunStatus;
use App\Enums\WorkflowStatus;
use App\Enums\WorkflowStepType;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Audit\AuditLogger;
use App\Services\Marketing\Drivers\DriverRegistry;
use App\Services\Marketing\TemplateRegistrations;
use Illuminate\Validation\ValidationException;

/**
 * A workflow's life: a draft is activated (its steps are fixed from then
 * on), paused and resumed, and archived, which stops the runs under way.
 */
class WorkflowManager
{
    public function __construct(
        private WorkflowEngine $engine,
        private DriverRegistry $drivers,
        private AuditLogger $audit,
        private TemplateRegistrations $registrations,
    ) {}

    /**
     * What stops the workflow from running.
     *
     * @return list<string>
     */
    public function problems(Workflow $workflow): array
    {
        try {
            WorkflowDefinition::check([
                'trigger' => $workflow->trigger,
                'trigger_value' => $workflow->trigger_value,
                'entry_rules' => $workflow->entry_rules ?? [],
                'exit_rules' => $workflow->exit_rules ?? [],
                'steps' => $workflow->steps,
            ], $workflow->workspace_id);
        } catch (ValidationException $exception) {
            return [(string) collect($exception->errors())->flatten()->first()];
        }

        $problems = [];

        foreach ($workflow->steps as $index => $step) {
            if ($step['type'] !== WorkflowStepType::Send->value) {
                continue;
            }

            $template = MessageTemplate::query()->find($step['message_template_id']);
            $position = $index + 1;

            $problems[] = match (true) {
                $template === null || ! $template->is_active => "Step {$position}: the template is switched off.",
                $template->channel === MessageChannel::Email && blank($template->subject) => "Step {$position}: an email template needs a subject.",
                $this->drivers->for($template->channel) === null => "Step {$position}: no {$template->channel->getLabel()} provider is connected.",
                $this->registrations->sendingProblems($template) !== [] => "Step {$position}: ".$this->registrations->sendingProblems($template)[0],
                default => null,
            };
        }

        return array_values(array_filter($problems));
    }

    /**
     * Start (or resume) listening for the trigger.
     *
     * @throws ValidationException
     */
    public function activate(Workflow $workflow, User $user): void
    {
        if (($problems = $this->problems($workflow)) !== []) {
            throw ValidationException::withMessages(['workflow' => $problems[0]]);
        }

        $resuming = $workflow->status === WorkflowStatus::Paused;
        $moved = Workflow::query()->whereKey($workflow->getKey())->whereIn('status', [WorkflowStatus::Draft, WorkflowStatus::Paused])->update([
            'status' => WorkflowStatus::Active,
            'activated_at' => $workflow->activated_at ?? now(),
            'updated_at' => now(),
        ]);

        if ($moved === 0) {
            throw ValidationException::withMessages(['workflow' => 'Only a draft or paused workflow can be switched on.']);
        }

        $workflow->refresh();
        $this->audit->log($resuming ? 'workflow.resumed' : 'workflow.activated', ($resuming ? 'Resumed' : 'Switched on').' workflow "'.$workflow->name.'"', $workflow, [], $user);
    }

    /**
     * New leads are not started and runs under way wait, until resumed.
     *
     * @throws ValidationException
     */
    public function pause(Workflow $workflow, User $user): void
    {
        $moved = Workflow::query()->whereKey($workflow->getKey())->where('status', WorkflowStatus::Active)->update(['status' => WorkflowStatus::Paused, 'updated_at' => now()]);

        if ($moved === 0) {
            throw ValidationException::withMessages(['workflow' => 'Only an active workflow can be paused.']);
        }

        $workflow->refresh();
        $this->audit->log('workflow.paused', 'Paused workflow "'.$workflow->name.'"', $workflow, [], $user);
    }

    /**
     * Stop for good: runs under way end, messages waiting are not sent.
     *
     * @throws ValidationException
     */
    public function archive(Workflow $workflow, User $user): void
    {
        $moved = Workflow::query()->whereKey($workflow->getKey())->whereIn('status', [WorkflowStatus::Active, WorkflowStatus::Paused])->update(['status' => WorkflowStatus::Archived, 'updated_at' => now()]);

        if ($moved === 0) {
            throw ValidationException::withMessages(['workflow' => 'Only an active or paused workflow can be archived.']);
        }

        $stopped = 0;

        $workflow->runs()->where('status', WorkflowRunStatus::Active)->lazyById()->each(function ($run) use (&$stopped): void {
            $this->engine->stop($run, 'The workflow was archived.');
            $stopped++;
        });

        $workflow->refresh();
        $this->audit->log('workflow.archived', 'Archived workflow "'.$workflow->name.'"; '.$stopped.' run(s) stopped', $workflow, [], $user);
    }
}
