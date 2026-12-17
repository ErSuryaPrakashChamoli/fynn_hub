<?php

namespace App\Services\Marketing\Workflows;

use App\Enums\MarketingMessageStatus;
use App\Enums\SkipReason;
use App\Enums\WorkflowRunStatus;
use App\Enums\WorkflowStatus;
use App\Enums\WorkflowStepType;
use App\Enums\WorkflowTrigger;
use App\Filament\Resources\Leads\LeadResource;
use App\Jobs\AdvanceWorkflowRun;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Marketing\AudienceResolver;
use App\Services\Marketing\MessageSender;
use App\Services\Marketing\SendingRules;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;

/**
 * Starts workflows for leads (or for the agency's work: content, requests,
 * reviews, invoices) and moves each run through its steps.
 *
 * A run takes its steps one after another until a wait (it is picked up
 * again by the scheduler when the wait is over), a message that must wait
 * (quiet hours, a retry), or the end. Before every step the exit rules are
 * checked. One run is advanced by one worker at a time, and each step is
 * recorded before the next, so a crash repeats at most a notification;
 * a message is sent once per run and step.
 */
class WorkflowEngine
{
    /**
     * Steps taken in one go, a safeguard against a definition that loops.
     */
    public const int StepsPerTurn = 25;

    public const int HistoryLimit = 100;

    public function __construct(
        private AudienceResolver $audiences,
        private SendingRules $rules,
        private MessageSender $sender,
        private Entitlements $entitlements,
    ) {}

    /**
     * Whether any active workflow of the lead's client listens for this
     * trigger (a cheap check before queuing enrolment).
     */
    public function listens(Lead $lead, WorkflowTrigger $trigger): bool
    {
        return $this->listensIn($lead->workspace_id, $trigger);
    }

    /**
     * Whether any active workflow of the client listens for this trigger.
     */
    public function listensIn(int $workspaceId, WorkflowTrigger $trigger): bool
    {
        return Workflow::query()
            ->where('workspace_id', $workspaceId)
            ->where('trigger', $trigger)
            ->where('status', WorkflowStatus::Active)
            ->exists();
    }

    /**
     * Start every active workflow of the client that listens for the event;
     * each once per lead (or piece of work). A lead must also match the
     * workflow's entry rules.
     *
     * @param  Model  $subject  the lead, or the content, request, review or invoice the trigger is about
     * @return list<WorkflowRun> the runs started
     */
    public function enroll(Model $subject, WorkflowTrigger $trigger, ?string $value = null): array
    {
        if (! $subject instanceof ($trigger->subjectClass())) {
            return [];
        }

        $owner = $subject instanceof Lead
            ? ['lead_id' => $subject->getKey()]
            : ['subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey()];

        $workflows = Workflow::query()
            ->where('workspace_id', $subject->getAttribute('workspace_id'))
            ->where('trigger', $trigger)
            ->where('status', WorkflowStatus::Active)
            ->where(fn ($query) => $query->whereNull('trigger_value')->when($value !== null, fn ($query) => $query->orWhere('trigger_value', $value)))
            ->orderBy('id')
            ->get();

        $started = [];

        foreach ($workflows as $workflow) {
            if ($workflow->runs()->where($owner)->exists() || ($subject instanceof Lead && ! $this->audiences->matches($subject, $workflow->entry_rules ?? []))) {
                continue;
            }

            try {
                $started[] = WorkflowRun::query()->create([
                    'workspace_id' => $workflow->workspace_id,
                    'workflow_id' => $workflow->getKey(),
                    ...$owner,
                    'status' => WorkflowRunStatus::Active,
                    'step' => 0,
                    'next_run_at' => now(),
                    'history' => [$this->entry(null, 'Started: '.mb_lcfirst($trigger->getLabel()))],
                    'started_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        foreach ($started as $run) {
            AdvanceWorkflowRun::dispatch($run->getKey())->afterCommit();
        }

        return $started;
    }

    /**
     * Take the run's due steps.
     */
    public function advance(WorkflowRun $run): void
    {
        Cache::lock('workflow-run:'.$run->getKey(), 120)->get(function () use ($run): void {
            $run->refresh();

            if ($run->status !== WorkflowRunStatus::Active || ($run->next_run_at !== null && $run->next_run_at->isFuture())) {
                return;
            }

            $this->takeSteps($run);
        });
    }

    /**
     * End a run early (the workflow was archived).
     */
    public function stop(WorkflowRun $run, string $reason): void
    {
        $this->finish($run, WorkflowRunStatus::Stopped, $reason);
        $run->messages()->where('status', MarketingMessageStatus::Queued)->update(['status' => MarketingMessageStatus::Skipped, 'skip_reason' => SkipReason::Cancelled, 'updated_at' => now()]);
    }

    private function takeSteps(WorkflowRun $run): void
    {
        $workflow = $run->workflow;
        $subject = $run->lead_id !== null ? $run->lead : $run->subject;

        if ($workflow === null || $workflow->status === WorkflowStatus::Archived || ($subject === null && $run->lead_id !== null)) {
            $this->stop($run, 'The workflow was archived.');

            return;
        }

        if ($subject === null) {
            $this->finish($run, WorkflowRunStatus::Stopped, 'The '.str($workflow->trigger->subjectNoun())->singular().' no longer exists.');

            return;
        }

        if ($workflow->status !== WorkflowStatus::Active) {
            return;
        }

        $feature = $workflow->trigger->feature();

        if ($feature !== null && ! $this->entitlements->allows($feature)) {
            $this->finish($run, WorkflowRunStatus::Stopped, 'The plan no longer includes '.mb_lcfirst($feature->getLabel()).'.');

            return;
        }

        for ($turn = 0; $turn < self::StepsPerTurn; $turn++) {
            $exit = $subject instanceof Lead
                ? (filled($workflow->exit_rules) && $this->audiences->matches($subject, $workflow->exit_rules) ? 'The lead matched the exit rules.' : null)
                : WorkflowSubjects::ended($workflow->trigger, $subject);

            if ($exit !== null) {
                $this->finish($run, WorkflowRunStatus::Exited, $exit);

                return;
            }

            $step = $workflow->steps[$run->step] ?? null;

            if ($step === null) {
                $this->finish($run, WorkflowRunStatus::Completed, 'All steps done.');

                return;
            }

            $position = $run->step + 1;
            $type = WorkflowStepType::tryFrom((string) $step['type']);
            $continue = match (true) {
                $type === WorkflowStepType::Wait => $this->wait($run, $step, $position),
                $type === WorkflowStepType::Notify => $this->notify($run, $workflow, $subject, $step, $position),
                ! $subject instanceof Lead => $this->moveOn($run, $position, 'Step skipped: only waits and notifications apply to '.$workflow->trigger->subjectNoun().'.'),
                $type === WorkflowStepType::Send => $this->send($run, $subject, $step, $position),
                $type === WorkflowStepType::Condition => $this->condition($run, $subject, $step, $position),
                default => $this->moveOn($run, $position, 'Unknown step skipped.'),
            };

            if (! $continue) {
                return;
            }
        }

        $run->forceFill(['next_run_at' => now()->addMinute()])->save();
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function wait(WorkflowRun $run, array $step, int $position): bool
    {
        $until = CarbonImmutable::now()->addMinutes((int) $step['amount'] * WorkflowDefinition::WaitUnits[$step['unit']]);

        $run->forceFill([
            'step' => $run->step + 1,
            'next_run_at' => $until,
            'history' => $this->append($run, $position, 'Waiting until '.$until->setTimezone(TenantContext::organization()?->timezone ?? 'UTC')->format('d M Y, H:i').'.'),
        ])->save();

        return false;
    }

    /**
     * Send once per run and step, with the same rules as campaigns. A
     * message that must wait (quiet hours, a retry) holds the run until it
     * is sent, skipped or given up.
     *
     * @param  array<string, mixed>  $step
     */
    private function send(WorkflowRun $run, Lead $lead, array $step, int $position): bool
    {
        $template = MessageTemplate::query()->whereKey($step['message_template_id'])->where('workspace_id', $run->workspace_id)->first();
        $contact = $lead->contact;

        if ($template === null || ! $template->is_active || $contact === null) {
            return $this->moveOn($run, $position, $template === null || ! $template->is_active ? 'Not sent: the template is missing or switched off.' : 'Not sent: the person is unknown.');
        }

        $message = MarketingMessage::query()->firstOrCreate(
            ['workflow_run_id' => $run->getKey(), 'workflow_step' => $run->step],
            $this->newMessage($run, $lead, $template),
        );

        if ($message->status === MarketingMessageStatus::Queued && ($message->not_before === null || ! $message->not_before->isFuture())) {
            $message = $this->sender->send($message, $template);
        }

        if ($message->status === MarketingMessageStatus::Queued) {
            $run->forceFill(['next_run_at' => $message->not_before ?? now()->addMinute()])->save();

            return false;
        }

        return $this->moveOn($run, $position, match ($message->status) {
            MarketingMessageStatus::Sent => 'Sent "'.$template->name.'".',
            MarketingMessageStatus::Skipped => 'Not sent: '.mb_lcfirst((string) $message->skip_reason?->getLabel()).'.',
            default => 'Sending failed: '.$message->error,
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function newMessage(WorkflowRun $run, Lead $lead, MessageTemplate $template): array
    {
        $reason = $this->rules->skipReason($lead->contact, $template->channel, $template->purpose);

        return [
            'workspace_id' => $run->workspace_id,
            'contact_id' => $lead->contact_id,
            'lead_id' => $lead->getKey(),
            'channel' => $template->channel,
            'purpose' => $template->purpose,
            'status' => $reason === null ? MarketingMessageStatus::Queued : MarketingMessageStatus::Skipped,
            'skip_reason' => $reason,
            'not_before' => $reason === null && $template->channel->hasQuietHours() ? $this->rules->earliestSend($template->channel) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function condition(WorkflowRun $run, Lead $lead, array $step, int $position): bool
    {
        $matched = $this->audiences->matches($lead, (array) $step['rules']);
        $target = $matched ? $step['then'] : $step['else'];
        $note = $matched ? 'Condition met' : 'Condition not met';

        if ($target === 'stop') {
            $this->finish($run, WorkflowRunStatus::Completed, $note.': the workflow ends here.', $position);

            return false;
        }

        $next = $target === 'next' ? $run->step + 1 : (int) $target - 1;

        $run->forceFill([
            'step' => $next,
            'history' => $this->append($run, $position, $note.($target === 'next' ? '.' : ": on to step {$target}.")),
        ])->save();

        return true;
    }

    /**
     * Notify the chosen team members who can still see the lead (or the
     * work the workflow is about).
     *
     * @param  array<string, mixed>  $step
     */
    private function notify(WorkflowRun $run, Workflow $workflow, Model $subject, array $step, int $position): bool
    {
        $recipients = WorkflowDefinition::notifiableMembers($run->workspace_id, $workflow->trigger->recipientPermission())
            ->filter(fn ($user): bool => in_array($user->getKey(), (array) $step['user_ids'], true))
            ->values();
        $noun = $subject instanceof Lead ? 'lead' : (string) str($workflow->trigger->subjectNoun())->singular();

        if ($recipients->isNotEmpty()) {
            Notification::make()
                ->title($workflow->name.': '.($subject instanceof Lead ? $subject->reference : WorkflowSubjects::label($subject)))
                ->body($subject instanceof Lead ? trim(($subject->customer_name ?? '').' — '.$step['message'], ' —') : (string) $step['message'])
                ->icon('heroicon-o-bolt')
                ->actions([
                    Action::make('view')
                        ->label('Open the '.$noun)
                        ->url($subject instanceof Lead
                            ? LeadResource::getUrl('view', ['record' => $subject], panel: 'admin', tenant: TenantContext::organization())
                            : WorkflowSubjects::url($subject)),
                ])
                ->sendToDatabase($recipients->all());
        }

        return $this->moveOn($run, $position, $recipients->isEmpty() ? "Nobody to notify: the chosen members can no longer see this {$noun}." : 'Notified '.$recipients->pluck('name')->implode(', ').'.');
    }

    private function moveOn(WorkflowRun $run, int $position, string $note): bool
    {
        $run->forceFill([
            'step' => $run->step + 1,
            'history' => $this->append($run, $position, $note),
        ])->save();

        return true;
    }

    private function finish(WorkflowRun $run, WorkflowRunStatus $status, string $reason, ?int $position = null): void
    {
        $run->forceFill([
            'status' => $status,
            'end_reason' => $reason,
            'next_run_at' => null,
            'finished_at' => now(),
            'history' => $this->append($run, $position, $reason),
        ])->save();
    }

    /**
     * @return list<array{step: int|null, at: string, note: string}>
     */
    private function append(WorkflowRun $run, ?int $position, string $note): array
    {
        return array_slice([...($run->history ?? []), $this->entry($position, $note)], -self::HistoryLimit);
    }

    /**
     * @return array{step: int|null, at: string, note: string}
     */
    private function entry(?int $position, string $note): array
    {
        return ['step' => $position, 'at' => CarbonImmutable::now()->toIso8601String(), 'note' => $note];
    }
}
