<?php

namespace App\Services\Reports;

use App\Enums\ConsentSource;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessagePurpose;
use App\Enums\SkipReason;
use App\Enums\WorkflowRunStatus;
use App\Models\Campaign;
use App\Models\ConsentRecord;
use App\Models\MarketingClick;
use App\Models\MarketingMessage;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What campaigns and workflows did in a period: the messages prepared in
 * it (a campaign's audience fixed, a workflow step reached) by their state,
 * why messages were not sent, the people who clicked a link or
 * unsubscribed through a message, and each campaign's and workflow's
 * figures. Limited, like every
 * workspace-owned query, to the clients the member can see.
 */
class MarketingReport
{
    /**
     * @return array{prepared: int, sent: int, waiting: int, skipped: int, failed: int, marketing_sent: int, clicked: int, click_rate: ?float, unsubscribes: int, unsubscribe_rate: ?float}
     */
    public function totals(ReportFilters $filters, ?int $workspaceId = null): array
    {
        $row = $this->messages($filters, $workspaceId)->selectRaw($this->aggregates())->toBase()->first();
        $marketingSent = MarketingMessage::query()
            ->where('purpose', MessagePurpose::Marketing)
            ->where('status', MarketingMessageStatus::Sent)
            ->whereBetween('sent_at', $filters->between())
            ->when($workspaceId !== null, fn (Builder $query): Builder => $query->where('workspace_id', $workspaceId))
            ->count();
        $unsubscribes = $this->unsubscribedMessages($filters, $workspaceId)->count();
        $clicked = $this->clickedMessages($filters, $workspaceId)->count();

        return [
            ...$this->normalise((array) $row),
            'marketing_sent' => $marketingSent,
            'clicked' => $clicked,
            'click_rate' => $marketingSent === 0 ? null : round($clicked / $marketingSent * 100, 2),
            'unsubscribes' => $unsubscribes,
            'unsubscribe_rate' => $marketingSent === 0 ? null : round($unsubscribes / $marketingSent * 100, 2),
        ];
    }

    /**
     * Messages not sent in the period, by reason, most frequent first.
     *
     * @return array<string, int> reason label => messages
     */
    public function skipReasons(ReportFilters $filters, ?int $workspaceId = null): array
    {
        return $this->messages($filters, $workspaceId)
            ->where('status', MarketingMessageStatus::Skipped)
            ->selectRaw('skip_reason, COUNT(*) as total')
            ->groupBy('skip_reason')
            ->orderByDesc('total')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(SkipReason::tryFrom((string) $row->skip_reason)?->getLabel() ?? 'Other') => (int) $row->total])
            ->all();
    }

    /**
     * @return Collection<int, array{id: int, name: string, channel: string, prepared: int, sent: int, waiting: int, skipped: int, failed: int, clicked: int, unsubscribes: int}>
     */
    public function campaigns(ReportFilters $filters, ?int $workspaceId = null): Collection
    {
        $unsubscribes = $this->unsubscribedMessages($filters, $workspaceId)->whereNotNull('campaign_id')->countBy('campaign_id');
        $clicked = $this->clickedMessages($filters, $workspaceId)->whereNotNull('campaign_id')->countBy('campaign_id');
        $rows = $this->messages($filters, $workspaceId)
            ->whereNotNull('campaign_id')
            ->selectRaw('campaign_id, '.$this->aggregates())
            ->groupBy('campaign_id')
            ->toBase()
            ->get()
            ->keyBy('campaign_id');
        $campaigns = Campaign::query()->whereKey($rows->keys()->merge($unsubscribes->keys())->merge($clicked->keys())->unique()->all())->get(['id', 'name', 'channel'])->keyBy('id');

        return $campaigns
            ->map(fn (Campaign $campaign): array => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'channel' => $campaign->channel->getLabel(),
                ...$this->normalise((array) ($rows->get($campaign->id) ?? [])),
                'clicked' => (int) $clicked->get($campaign->id, 0),
                'unsubscribes' => (int) $unsubscribes->get($campaign->id, 0),
            ])
            ->sortByDesc('sent')
            ->values();
    }

    /**
     * Runs started in the period by where they stand now, and the
     * messages each workflow prepared in the period.
     *
     * @return Collection<int, array{id: int, name: string, started: int, active: int, completed: int, exited: int, stopped: int, sent: int, skipped: int, clicked: int, unsubscribes: int}>
     */
    public function workflows(ReportFilters $filters, ?int $workspaceId = null): Collection
    {
        $runs = WorkflowRun::query()
            ->whereBetween('started_at', $filters->between())
            ->when($workspaceId !== null, fn (Builder $query): Builder => $query->where('workspace_id', $workspaceId))
            ->selectRaw('workflow_id, status, COUNT(*) as total')
            ->groupBy('workflow_id', 'status')
            ->toBase()
            ->get()
            ->groupBy('workflow_id');
        $workflowMessages = $this->messages($filters, $workspaceId)->whereNotNull('workflow_run_id')->get(['workflow_run_id', 'status']);
        $unsubscribed = $this->unsubscribedMessages($filters, $workspaceId)->whereNotNull('workflow_run_id');
        $clickedMessages = $this->clickedMessages($filters, $workspaceId)->whereNotNull('workflow_run_id');
        $runWorkflows = $workflowMessages->pluck('workflow_run_id')->merge($unsubscribed->pluck('workflow_run_id'))->merge($clickedMessages->pluck('workflow_run_id'))->unique()->chunk(1000)
            ->reduce(fn (Collection $map, Collection $chunk): Collection => $map->union(WorkflowRun::query()->whereKey($chunk->all())->pluck('workflow_id', 'id')), collect());
        $messages = $workflowMessages->groupBy(fn (MarketingMessage $message): int => (int) $runWorkflows->get($message->workflow_run_id));
        $unsubscribes = $unsubscribed->countBy(fn (MarketingMessage $message): int => (int) $runWorkflows->get($message->workflow_run_id));
        $clicked = $clickedMessages->countBy(fn (MarketingMessage $message): int => (int) $runWorkflows->get($message->workflow_run_id));
        $ids = $runs->keys()->merge($messages->keys())->merge($unsubscribes->keys())->merge($clicked->keys())->unique()->all();

        return Workflow::query()->whereKey($ids)->get(['id', 'name'])
            ->map(function (Workflow $workflow) use ($runs, $messages, $clicked, $unsubscribes): array {
                $byStatus = collect($runs->get($workflow->id, []))->mapWithKeys(fn (object $row): array => [(string) $row->status => (int) $row->total]);
                $sent = collect($messages->get($workflow->id, []));

                return [
                    'id' => $workflow->id,
                    'name' => $workflow->name,
                    'started' => (int) $byStatus->sum(),
                    'active' => (int) $byStatus->get(WorkflowRunStatus::Active->value, 0),
                    'completed' => (int) $byStatus->get(WorkflowRunStatus::Completed->value, 0),
                    'exited' => (int) $byStatus->get(WorkflowRunStatus::Exited->value, 0),
                    'stopped' => (int) $byStatus->get(WorkflowRunStatus::Stopped->value, 0),
                    'sent' => $sent->where('status', MarketingMessageStatus::Sent)->count(),
                    'skipped' => $sent->where('status', MarketingMessageStatus::Skipped)->count(),
                    'clicked' => (int) $clicked->get($workflow->id, 0),
                    'unsubscribes' => (int) $unsubscribes->get($workflow->id, 0),
                ];
            })
            ->sortByDesc('started')
            ->values();
    }

    /**
     * @return Builder<MarketingMessage>
     */
    private function messages(ReportFilters $filters, ?int $workspaceId): Builder
    {
        return MarketingMessage::query()
            ->whereBetween('created_at', $filters->between())
            ->when($workspaceId !== null, fn (Builder $query): Builder => $query->where('workspace_id', $workspaceId));
    }

    /**
     * The messages whose unsubscribe link was used in the period, or that
     * the person opted out from on the channel (a STOP reply on WhatsApp).
     *
     * @return Collection<int, MarketingMessage>
     */
    private function unsubscribedMessages(ReportFilters $filters, ?int $workspaceId): Collection
    {
        $ids = ConsentRecord::query()
            ->whereIn('source', [ConsentSource::Unsubscribe, ConsentSource::ChannelOptOut])
            ->whereBetween('captured_at', $filters->between())
            ->get(['id', 'evidence'])
            ->map(fn (ConsentRecord $record): int => (int) ($record->evidence['marketing_message_id'] ?? 0))
            ->filter()
            ->unique();

        return $ids->chunk(1000)->flatMap(fn (Collection $chunk): Collection => MarketingMessage::query()
            ->whereKey($chunk->all())
            ->when($workspaceId !== null, fn (Builder $query): Builder => $query->where('workspace_id', $workspaceId))
            ->get(['id', 'campaign_id', 'workflow_run_id']))
            ->values();
    }

    /**
     * The messages with a link clicked in the period, each once however
     * often it was clicked.
     *
     * @return Collection<int, MarketingMessage>
     */
    private function clickedMessages(ReportFilters $filters, ?int $workspaceId): Collection
    {
        $ids = MarketingClick::query()
            ->whereBetween('clicked_at', $filters->between())
            ->when($workspaceId !== null, fn (Builder $query): Builder => $query->where('workspace_id', $workspaceId))
            ->distinct()
            ->pluck('marketing_message_id');

        return $ids->chunk(1000)->flatMap(fn (Collection $chunk): Collection => MarketingMessage::query()
            ->whereKey($chunk->all())
            ->get(['id', 'campaign_id', 'workflow_run_id']))
            ->values();
    }

    /**
     * Portable SQL; status values are inlined from the PHP enum.
     */
    private function aggregates(): string
    {
        $count = fn (MarketingMessageStatus $status): string => "SUM(CASE WHEN status = '{$status->value}' THEN 1 ELSE 0 END)";

        return implode(', ', [
            'COUNT(*) as prepared',
            $count(MarketingMessageStatus::Sent).' as sent',
            $count(MarketingMessageStatus::Queued).' as waiting',
            $count(MarketingMessageStatus::Skipped).' as skipped',
            $count(MarketingMessageStatus::Failed).' as failed',
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{prepared: int, sent: int, waiting: int, skipped: int, failed: int}
     */
    private function normalise(array $row): array
    {
        return [
            'prepared' => (int) ($row['prepared'] ?? 0),
            'sent' => (int) ($row['sent'] ?? 0),
            'waiting' => (int) ($row['waiting'] ?? 0),
            'skipped' => (int) ($row['skipped'] ?? 0),
            'failed' => (int) ($row['failed'] ?? 0),
        ];
    }
}
