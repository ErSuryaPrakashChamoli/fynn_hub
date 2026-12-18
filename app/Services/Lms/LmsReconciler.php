<?php

namespace App\Services\Lms;

use App\Enums\AlertSeverity;
use App\Enums\InboundChannel;
use App\Enums\Integration;
use App\Enums\IntegrationType;
use App\Jobs\ProcessLmsEvent;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Services\Intake\InboundRecorder;
use App\Services\Monitoring\AlertManager;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Catches up with an LMS when events were missed: lists the leads the LMS
 * changed since the last successful run with it, and for each lead behind
 * the LMS fetches the missing events (recorded in the inbox like pushed
 * events) or, failing that, applies the LMS's current state. Each LMS, the
 * organization's and any client's own, is compared on its own and only for
 * the leads that belong with it.
 */
class LmsReconciler
{
    public function __construct(
        private TenantLmsClient $lms,
        private LmsEventProcessor $processor,
        private InboundRecorder $inbox,
        private AlertManager $alerts,
    ) {}

    /**
     * Compares every LMS the current organization and its clients have
     * connected; with none, records one skipped run.
     *
     * @return Collection<int, ReconciliationRun>
     */
    public function runAll(?User $triggeredBy = null): Collection
    {
        $connections = $this->connections();

        return $connections->isEmpty()
            ? collect([$this->run($triggeredBy)])
            : $connections->map(fn (IntegrationConnection $connection): ReconciliationRun => $this->run($triggeredBy, $connection));
    }

    /**
     * The usable LMS connections of the current organization, its own
     * first.
     *
     * @return Collection<int, IntegrationConnection>
     */
    public function connections(): Collection
    {
        return IntegrationConnection::query()
            ->where('type', IntegrationType::Lms)
            ->orderBy('workspace_key')
            ->get()
            ->filter(fn (IntegrationConnection $connection): bool => $connection->isUsable())
            ->values()
            ->toBase();
    }

    /**
     * Compares one LMS: the given connection's, or the organization's own.
     */
    public function run(?User $triggeredBy = null, ?IntegrationConnection $connection = null): ReconciliationRun
    {
        $connection ??= IntegrationConnection::forCurrentTenant(IntegrationType::Lms);
        $lms = $this->lms->through($connection);
        $run = ReconciliationRun::query()->create(['workspace_id' => $connection?->workspace_id, 'status' => 'running', 'started_at' => now(), 'triggered_by' => $triggeredBy?->getKey()]);

        if ($connection === null || ! $lms->isConfigured()) {
            $run->forceFill(['status' => 'skipped', 'finished_at' => now(), 'error' => 'This organization has no enabled LMS connection.'])->save();

            return $run;
        }

        $alert = IntegrationConnection::alertKey('lms.reconciliation_failed', $connection);
        $since = ReconciliationRun::query()->where('workspace_id', $connection->workspace_id)->where('status', 'completed')->latest('started_at')->value('started_at');
        $since = $since === null ? now()->subDays(7) : $since->copy()->subHour();

        try {
            $cursor = null;

            do {
                $page = $lms->listLeads($since, $cursor);

                if (! $page->successful()) {
                    throw new \RuntimeException($page->error ?? 'Could not list LMS leads.');
                }

                foreach ((array) $page->get('data', []) as $remote) {
                    $this->reconcileLead($run, $connection, $lms, (array) $remote);
                }

                $cursor = $page->get('next_cursor');
            } while (is_string($cursor) && $cursor !== '');

            $run->forceFill(['status' => 'completed', 'finished_at' => now()])->save();
            $this->alerts->resolve($alert);
        } catch (Throwable $exception) {
            report($exception);
            $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => $exception->getMessage()])->save();
            $this->alerts->raise($alert, AlertSeverity::Warning, IntegrationConnection::alertTitle('LMS reconciliation failed', $connection), $exception->getMessage(), Integration::Lms);
        }

        return $run;
    }

    /**
     * @param  array<string, mixed>  $remote
     */
    private function reconcileLead(ReconciliationRun $run, IntegrationConnection $connection, LmsClient $lms, array $remote): void
    {
        $run->increment('checked');
        $lead = Lead::query()->with('lmsState')->where('central_lead_id', (string) ($remote['central_lead_id'] ?? ''))->first();

        if ($lead === null) {
            $run->increment('mismatches');
            $run->items()->create(['issue' => 'unknown_in_fynnhub', 'details' => ['central_lead_id' => $remote['central_lead_id'] ?? null, 'lms_record_id' => $remote['lms_record_id'] ?? null]]);

            return;
        }

        if ($lead->currentLmsScope() !== $connection->scope()) {
            $run->increment('mismatches');
            $run->items()->create(['lead_id' => $lead->getKey(), 'issue' => 'belongs_with_another_lms', 'details' => ['lms_record_id' => $remote['lms_record_id'] ?? null]]);

            return;
        }

        $remoteSequence = (int) ($remote['sequence'] ?? 0);
        $localSequence = (int) ($lead->lmsState?->last_sequence ?? 0);

        if ($remoteSequence <= $localSequence) {
            return;
        }

        $run->increment('mismatches');
        $events = $lms->leadEvents($lead->central_lead_id, $localSequence);
        $recovered = 0;

        if ($events->successful()) {
            foreach ((array) $events->get('data', []) as $event) {
                if (! is_array($event) || blank($event['event_id'] ?? null)) {
                    continue;
                }

                $message = $this->inbox->recordPayload(InboundChannel::LmsEvent, $event, LmsEventProcessor::externalId($connection->scope(), (string) $event['event_id']), (string) ($event['event_type'] ?? 'unknown'));

                if ($message->wasRecentlyCreated) {
                    ProcessLmsEvent::dispatch($message->getKey(), acceptGap: true);
                    $recovered++;
                }
            }
        }

        if ($recovered === 0 && isset($remote['state']) && is_array($remote['state'])) {
            $this->processor->applySnapshot($lead, ['lms_record_type' => $remote['lms_record_type'] ?? null, 'lms_record_id' => $remote['lms_record_id'] ?? null, ...$remote['state']], $remoteSequence);
        }

        $run->increment('updated');
        $run->items()->create([
            'lead_id' => $lead->getKey(),
            'issue' => 'behind_lms',
            'details' => ['local_sequence' => $localSequence, 'lms_sequence' => $remoteSequence, 'events_recovered' => $recovered],
        ]);
    }
}
