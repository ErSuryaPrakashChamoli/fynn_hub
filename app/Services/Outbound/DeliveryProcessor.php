<?php

namespace App\Services\Outbound;

use App\Enums\AlertSeverity;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\Integration;
use App\Models\DeliveryAttempt;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Lms\LmsClient;
use App\Services\Lms\LmsPayloadBuilder;
use App\Services\Lms\LmsStateUpdater;
use App\Services\Monitoring\AlertManager;
use App\Services\Website\WebsiteStatusClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one outbox row and decides what its reply means. A delivery is
 * claimed atomically (pending/retrying -> sending), so it is never sent by
 * two workers at once; the idempotency key is the same on every attempt, so
 * a retry after a lost reply cannot create a second LMS record.
 *
 * LMS replies: 201/200 with lms_record_id = accepted; 409 = already in LMS;
 * 422 = rejected (not retried); no reply, 401, 403, 408, 429 and 5xx =
 * retried on the configured schedule until max_age_hours, then failed;
 * any other reply = failed. A 2xx without an LMS record id is never taken
 * as success.
 */
class DeliveryProcessor
{
    public function __construct(
        private LmsClient $lms,
        private WebsiteStatusClient $website,
        private LmsPayloadBuilder $payloads,
        private LmsStateUpdater $lmsState,
        private AlertManager $alerts,
        private AuditLogger $audit,
    ) {}

    public function process(int $deliveryId, ?User $triggeredBy = null): ?OutboundDelivery
    {
        $claimed = OutboundDelivery::query()
            ->whereKey($deliveryId)
            ->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Retrying])
            ->update(['status' => DeliveryStatus::Sending, 'last_attempted_at' => now(), 'updated_at' => now()]);

        if ($claimed === 0) {
            return null;
        }

        $delivery = OutboundDelivery::query()->with('lead')->findOrFail($deliveryId);

        if ($delivery->target === DeliveryTarget::Lms && $delivery->attempts === 0) {
            // Nothing has reached the LMS yet: send the lead's latest details.
            $delivery->payload = $this->payloads->build($delivery->lead);
        }

        $delivery->attempts++;
        $delivery->first_attempted_at ??= now();

        $response = match ($delivery->target) {
            DeliveryTarget::Lms => $this->lms->createLead($delivery->payload, $delivery->idempotency_key),
            DeliveryTarget::Website => $this->website->push($delivery->payload, $delivery->idempotency_key),
        };

        $outcome = $this->outcome($delivery, $response);

        DeliveryAttempt::query()->create([
            'outbound_delivery_id' => $delivery->getKey(),
            'attempt' => $delivery->attempts,
            'outcome' => $outcome->value,
            'http_status' => $response->status,
            'duration_ms' => $response->durationMs,
            'error' => $response->error,
            'response_excerpt' => $response->json === null ? null : Str::limit((string) json_encode($response->json), 1000),
            'triggered_by' => $triggeredBy?->getKey(),
            'attempted_at' => now(),
        ]);

        $delivery->forceFill([
            'status' => $outcome,
            'last_http_status' => $response->status,
            'last_error' => $outcome === DeliveryStatus::Delivered ? null : $this->errorText($delivery, $response),
            'response_body' => $response->json,
            'remote_id' => $response->get('lms_record_id', $delivery->remote_id),
            'next_attempt_at' => $outcome === DeliveryStatus::Retrying ? $this->nextAttemptAt($delivery) : null,
            'completed_at' => $outcome->isFinal() ? now() : null,
        ])->save();

        $this->applyToLead($delivery, $outcome, $response);

        return $delivery;
    }

    /**
     * Put a failed, rejected or waiting delivery back in the queue now.
     */
    public function retryNow(OutboundDelivery $delivery, User $user): void
    {
        $delivery->forceFill([
            'status' => DeliveryStatus::Retrying,
            'next_attempt_at' => now(),
            'first_attempted_at' => $delivery->status->isFinal() ? now() : $delivery->first_attempted_at,
            'completed_at' => null,
        ])->save();

        $this->audit->log('delivery.retried', 'Retried delivery '.$delivery->uuid.' to '.$delivery->target->getLabel(), $delivery, user: $user);
    }

    public function cancel(OutboundDelivery $delivery, User $user): void
    {
        $delivery->forceFill(['status' => DeliveryStatus::Cancelled, 'next_attempt_at' => null, 'completed_at' => now()])->save();

        $this->audit->log('delivery.cancelled', 'Cancelled delivery '.$delivery->uuid.' to '.$delivery->target->getLabel(), $delivery, user: $user);
    }

    /**
     * The job crashed (exception or timeout) after claiming the delivery.
     */
    public function recordCrash(int $deliveryId, ?Throwable $exception): void
    {
        $delivery = OutboundDelivery::query()->find($deliveryId);

        if ($delivery === null || $delivery->status !== DeliveryStatus::Sending) {
            return;
        }

        $delivery->forceFill([
            'status' => DeliveryStatus::Retrying,
            'last_error' => 'Worker error: '.Str::limit((string) $exception?->getMessage(), 500),
            'next_attempt_at' => $this->nextAttemptAt($delivery),
        ])->save();
    }

    private function outcome(OutboundDelivery $delivery, RemoteResponse $response): DeliveryStatus
    {
        $status = $response->status;

        if ($delivery->target === DeliveryTarget::Lms && $response->successful()) {
            return $response->get('accepted') !== false && filled($response->get('lms_record_id'))
                ? DeliveryStatus::Delivered
                : $this->retryOrFail($delivery);
        }

        return match (true) {
            $response->successful() => DeliveryStatus::Delivered,
            $status === 409 => $delivery->target === DeliveryTarget::Lms ? DeliveryStatus::Duplicate : DeliveryStatus::Delivered,
            $status === 422 => DeliveryStatus::Rejected,
            $response->isRetryable() => $this->retryOrFail($delivery),
            default => DeliveryStatus::Failed,
        };
    }

    private function retryOrFail(OutboundDelivery $delivery): DeliveryStatus
    {
        $deadline = $delivery->first_attempted_at->copy()->addHours((int) config('fynnhub.retries.max_age_hours'));

        return $this->nextAttemptAt($delivery)->lte($deadline) ? DeliveryStatus::Retrying : DeliveryStatus::Failed;
    }

    private function nextAttemptAt(OutboundDelivery $delivery): Carbon
    {
        $schedule = (array) config('fynnhub.retries.schedule');
        $index = min(max($delivery->attempts - 1, 0), count($schedule) - 1);

        return now()->addSeconds((int) $schedule[$index]);
    }

    private function errorText(OutboundDelivery $delivery, RemoteResponse $response): ?string
    {
        if ($response->successful() && $delivery->target === DeliveryTarget::Lms && blank($response->get('lms_record_id'))) {
            return 'LMS answered '.$response->status.' without an lms_record_id; not treated as delivered.';
        }

        return $response->error;
    }

    private function applyToLead(OutboundDelivery $delivery, DeliveryStatus $outcome, RemoteResponse $response): void
    {
        if ($delivery->target !== DeliveryTarget::Lms) {
            if ($outcome === DeliveryStatus::Failed) {
                $this->alerts->raise('website.status_push_failed', AlertSeverity::Warning, 'Website status push failed', $delivery->last_error, Integration::Website, ['delivery' => $delivery->uuid]);
            }

            return;
        }

        $lead = $delivery->lead;

        match ($outcome) {
            DeliveryStatus::Delivered => $this->lmsState->markAccepted(
                $lead,
                $response->get('lms_record_type'),
                (string) $response->get('lms_record_id'),
                array_values(array_filter((array) $response->get('warnings', []), 'is_string')),
            ),
            DeliveryStatus::Duplicate => $this->lmsState->markDuplicate($lead, $response->get('lms_record_type'), $response->get('lms_record_id')),
            DeliveryStatus::Rejected => $this->lmsState->markRejected(
                $lead,
                array_values(array_filter((array) $response->get('reason_codes', []), 'is_string')),
                $response->get('message'),
            ),
            DeliveryStatus::Failed => $this->lmsState->markFailed($lead, (string) $delivery->last_error),
            default => null,
        };

        if ($outcome === DeliveryStatus::Failed) {
            $this->alerts->raise('lms.delivery_failed', AlertSeverity::Critical, 'Leads could not be delivered to the LMS', $delivery->last_error, Integration::Lms, ['last_delivery' => $delivery->uuid]);
        }

        if (in_array($response->status, [401, 403], true)) {
            $this->alerts->raise('lms.auth_rejected', AlertSeverity::Critical, 'The LMS rejected FynnHub\'s credentials', $response->error, Integration::Lms);
        }
    }
}
