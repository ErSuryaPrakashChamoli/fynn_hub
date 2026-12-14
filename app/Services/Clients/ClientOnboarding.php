<?php

namespace App\Services\Clients;

use App\Models\OnboardingTask;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * A client's onboarding checklist: created from the organization's list
 * (settings `onboarding_checklist`) or the default one, and complete when
 * every task is done.
 */
class ClientOnboarding
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Create the checklist unless the client already has one.
     *
     * @return int The number of tasks created.
     */
    public function start(Workspace $workspace): int
    {
        if ($workspace->onboardingTasks()->exists()) {
            return 0;
        }

        $titles = $this->checklist($workspace);

        foreach (array_values($titles) as $position => $title) {
            $workspace->onboardingTasks()->create(['title' => $title, 'sort_order' => $position + 1]);
        }

        $workspace->forceFill(['onboarding_completed_at' => null])->save();

        return count($titles);
    }

    public function complete(OnboardingTask $task, User $user): void
    {
        DB::transaction(function () use ($task, $user): void {
            if (! $task->isDone()) {
                $task->forceFill(['completed_at' => now(), 'completed_by_user_id' => $user->getKey()])->save();
            }

            $workspace = Workspace::query()->lockForUpdate()->findOrFail($task->workspace_id);
            $remaining = OnboardingTask::query()->where('workspace_id', $workspace->getKey())->whereNull('completed_at')->exists();

            if (! $remaining && $workspace->onboarding_completed_at === null) {
                $workspace->forceFill(['onboarding_completed_at' => now()])->save();
                $this->audit->log('client.onboarding_completed', "Onboarding of {$workspace->name} completed", $workspace, user: $user);
            }
        });
    }

    public function reopen(OnboardingTask $task): void
    {
        DB::transaction(function () use ($task): void {
            $task->forceFill(['completed_at' => null, 'completed_by_user_id' => null])->save();
            Workspace::query()->whereKey($task->workspace_id)->update(['onboarding_completed_at' => null]);
        });
    }

    /**
     * @return array{done: int, total: int}
     */
    public function progress(Workspace $workspace): array
    {
        $tasks = OnboardingTask::query()->where('workspace_id', $workspace->getKey());

        return [
            'done' => (clone $tasks)->whereNotNull('completed_at')->count(),
            'total' => $tasks->count(),
        ];
    }

    /**
     * @return list<string>
     */
    private function checklist(Workspace $workspace): array
    {
        $configured = data_get($workspace->organization?->settings, 'onboarding_checklist');
        $titles = is_array($configured) && $configured !== [] ? $configured : config('fynnhub.clients.onboarding_checklist');

        return array_values(array_filter(array_map(fn (mixed $title): string => trim((string) $title), $titles), fn (string $title): bool => $title !== ''));
    }
}
