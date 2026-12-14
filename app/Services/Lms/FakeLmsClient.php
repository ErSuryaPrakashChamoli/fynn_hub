<?php

namespace App\Services\Lms;

use App\Services\Outbound\RemoteResponse;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * SIMULATION ONLY. An in-process stand-in for the FYNN-ON LMS API, selected
 * with FYNNHUB_LMS_DRIVER=fake outside production. It follows the contract in
 * docs/api/openapi.yaml; it proves FynnHub's side, never the real LMS.
 *
 * Scenarios by the last four digits of the mobile number:
 * 0000 rejected (422), 9999 duplicate (409), 5000 LMS unavailable (503),
 * anything else accepted (201). Every reply carries "simulated": true.
 */
class FakeLmsClient implements LmsClient
{
    private const string CachePrefix = 'fynnhub:fake-lms:';

    public function isConfigured(): bool
    {
        return true;
    }

    public function createLead(array $payload, string $idempotencyKey): RemoteResponse
    {
        $stored = Cache::get(self::CachePrefix.'key:'.$idempotencyKey);

        if (is_array($stored)) {
            return new RemoteResponse(200, [...$stored, 'replayed' => true, 'simulated' => true], 5);
        }

        $mobile = (string) data_get($payload, 'data.mobile_number', '');

        $response = match (substr($mobile, -4)) {
            '0000' => new RemoteResponse(422, ['accepted' => false, 'reason_codes' => ['invalid_mobile'], 'message' => 'Simulated rejection.', 'simulated' => true], 5, 'LMS answered 422: Simulated rejection.'),
            '9999' => new RemoteResponse(409, ['accepted' => false, 'duplicate' => true, 'lms_record_type' => 'ai_customer_record', 'lms_record_id' => 'SIM-DUP-'.substr($mobile, -4), 'simulated' => true], 5, 'LMS answered 409.'),
            '5000' => new RemoteResponse(503, ['message' => 'Simulated outage.', 'simulated' => true], 5, 'LMS answered 503: Simulated outage.'),
            default => null,
        };

        if ($response !== null) {
            return $response;
        }

        $record = [
            'accepted' => true,
            'central_lead_id' => $payload['central_lead_id'] ?? null,
            'lms_record_type' => 'ai_customer_record',
            'lms_record_id' => 'SIM-'.Str::upper(Str::random(8)),
            'warnings' => [],
        ];

        Cache::put(self::CachePrefix.'key:'.$idempotencyKey, $record, now()->addDay());
        Cache::put(self::CachePrefix.'lead:'.$record['central_lead_id'], [...$record, 'status' => 'pending'], now()->addDay());

        return new RemoteResponse(201, [...$record, 'simulated' => true], 5);
    }

    public function showLead(string $centralLeadId): RemoteResponse
    {
        $record = Cache::get(self::CachePrefix.'lead:'.$centralLeadId);

        return is_array($record)
            ? new RemoteResponse(200, [...$record, 'simulated' => true], 5)
            : new RemoteResponse(404, ['message' => 'Not found.', 'simulated' => true], 5, 'LMS answered 404.');
    }

    public function listLeads(?CarbonInterface $updatedSince = null, ?string $cursor = null, int $limit = 100): RemoteResponse
    {
        return new RemoteResponse(200, ['data' => [], 'next_cursor' => null, 'simulated' => true], 5);
    }

    public function leadEvents(string $centralLeadId, int $afterSequence = 0): RemoteResponse
    {
        return new RemoteResponse(200, ['data' => [], 'simulated' => true], 5);
    }

    public function health(): RemoteResponse
    {
        return new RemoteResponse(200, ['status' => 'ok', 'simulated' => true], 5);
    }
}
