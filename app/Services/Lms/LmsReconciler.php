<?php

namespace App\Services\Lms;

use App\Enums\AlertSeverity;
use App\Enums\InboundChannel;
use App\Enums\Integration;
use App\Jobs\ProcessLmsEvent;
use App\Models\Lead;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Services\Intake\InboundRecorder;
use App\Services\Monitoring\AlertManager;
use Throwable;

/**
 * Catches up with the LMS when events were missed: lists the leads the LMS
 * changed since the last successful run, and for each lead behind the LMS
 * fetches the missing events (recorded in the inbox like pushed events) or,
 * failing that, applies the LMS's current state.
 */
class LmsReconciler
{
    public function __construct(
        private LmsClient $lms,
        private LmsEventProcessor $processor,
        private InboundRecorder $inbox,
        private AlertManager $alerts,
    ) {}

    public function run(?User $triggeredBy = null): ReconciliationRun
    {
        $run = ReconciliationRun::query()->create(['status' => 'running', 'started_at' => now(), 'triggered_by' => $triggeredBy?->getKey()]);

        if (! config('fynnhub.lms.enabled') || ! $this->lms->isConfigured()) {
            $run->forceFill(['status' => 'skipped', 'finished_at' => now(), 'error' => 'The LMS integration is off.'])->save();

            return $run;
        }

        $since = ReconciliationRun::query()->where('status', 'completed')->latest('started_at')->value('started_at');
        $since = $since === null ? now()->subDays(7) : $since->copy()->subHour();

        try {
            $cursor = null;

            do {
                $page = $this->lms->listLeads($since, $cursor);

                if (! $page->successful()) {
                    throw new \RuntimeException($page->error ?? 'Could not list LMS leads.');
                }

                foreach ((array) $page->get('data', []) as $remote) {
                    $this->reconcileLead($run, (array) $remote);
                }

                $cursor = $page->get('next_cursor');
            } while (is_string($cursor) && $cursor !== '');

            $run->forceFill(['status' => 'completed', 'finished_at' => now()])->save();
            $this->alerts->resolve('lms.reconciliation_failed');
        } catch (Throwable $exception) {
            report($exception);
            $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => $exception->getMessage()])->save();
            $this->alerts->raise('lms.reconciliation_failed', AlertSeverity::Warning, 'LMS reconciliation failed', $exception->getMessage(), Integration::Lms);
        }

        return $run;
    }

    /**
     * @param  array<string, mixed>  $remote
     */
    private function reconcileLead(ReconciliationRun $run, array $remote): void
    {
        $run->increment('checked');
        $lead = Lead::query()->with('lmsState')->where('central_lead_id', (string) ($remote['central_lead_id'] ?? ''))->first();

        if ($lead === null) {
            $run->increment('mismatches');
            $run->items()->create(['issue' => 'unknown_in_fynnhub', 'details' => ['central_lead_id' => $remote['central_lead_id'] ?? null, 'lms_record_id' => $remote['lms_record_id'] ?? null]]);

            return;
        }

        $remoteSequence = (int) ($remote['sequence'] ?? 0);
        $localSequence = (int) ($lead->lmsState?->last_sequence ?? 0);

        if ($remoteSequence <= $localSequence) {
            return;
        }

        $run->increment('mismatches');
        $events = $this->lms->leadEvents($lead->central_lead_id, $localSequence);
        $recovered = 0;

        if ($events->successful()) {
            foreach ((array) $events->get('data', []) as $event) {
                if (! is_array($event) || blank($event['event_id'] ?? null)) {
                    continue;
                }

                $message = $this->inbox->recordPayload(InboundChannel::LmsEvent, $event, (string) $event['event_id'], (string) ($event['event_type'] ?? 'unknown'));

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
