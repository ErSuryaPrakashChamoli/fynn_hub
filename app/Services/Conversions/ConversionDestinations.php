<?php

namespace App\Services\Conversions;

use App\Enums\ConversionPlatform;
use App\Enums\ConversionStage;
use App\Enums\DeliveryStatus;
use App\Models\ConversionDestination;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Monitoring\AlertManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Connecting a client's GA4 property or Meta dataset, naming the event
 * each stage is sent as, and checking the setup: GA4's validation server
 * checks the events (not the API secret), and Meta receives a test event
 * under the dataset's test event code, shown only in Events Manager's
 * Test events tab. A client reports to each platform once. Switching a
 * destination off cancels the conversions still waiting for it.
 */
class ConversionDestinations
{
    /**
     * Event names GA4 keeps for itself.
     *
     * @var list<string>
     */
    private const array Ga4ReservedNames = [
        'ad_activeview', 'ad_click', 'ad_exposure', 'ad_impression', 'ad_query', 'ad_reward', 'adunit_exposure',
        'app_background', 'app_clear_data', 'app_exception', 'app_install', 'app_remove', 'app_store_refund',
        'app_update', 'app_upgrade', 'dynamic_link_app_open', 'dynamic_link_app_update', 'dynamic_link_first_open',
        'error', 'firebase_campaign', 'first_open', 'first_visit', 'in_app_purchase', 'notification_dismiss',
        'notification_foreground', 'notification_open', 'notification_receive', 'notification_send', 'os_update',
        'screen_view', 'session_start', 'user_engagement',
    ];

    public function __construct(
        private Ga4Sender $ga4,
        private MetaConversionsSender $meta,
        private AlertManager $alerts,
    ) {}

    /**
     * @param  array<string, ?string>  $stages  stage => event name; blank = not sent
     *
     * @throws ValidationException
     */
    public function connect(int $workspaceId, ConversionPlatform $platform, string $accountId, string $secret, array $stages, bool $sendValues, ?string $testEventCode, User $actor): ConversionDestination
    {
        $accountId = $this->accountId($platform, $accountId);
        $secret = trim($secret);
        $stages = $this->stages($stages);
        $testEventCode = $this->testEventCode($platform, $testEventCode);

        $problems = [
            ...$this->accountProblems($platform, $accountId, $secret),
            ...$this->stageProblems($platform, $stages),
            ...$this->testEventCodeProblems($platform, $testEventCode),
        ];

        if (! Workspace::query()->whereKey($workspaceId)->exists()) {
            $problems['workspace_id'] = 'Choose one of your clients.';
        }

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        try {
            return ConversionDestination::query()->create([
                'workspace_id' => $workspaceId,
                'platform' => $platform,
                'account_id' => $accountId,
                'secret' => $secret,
                'test_event_code' => $testEventCode,
                'stages' => $stages,
                'send_values' => $sendValues,
                'is_active' => true,
                'created_by_user_id' => $actor->getKey(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['workspace_id' => 'This client already reports to '.$platform->getLabel().'. Change that destination instead.']);
        }
    }

    /**
     * @param  array<string, ?string>  $stages
     *
     * @throws ValidationException
     */
    public function update(ConversionDestination $destination, array $stages, bool $sendValues, ?string $testEventCode): ConversionDestination
    {
        $stages = $this->stages($stages);
        $testEventCode = $this->testEventCode($destination->platform, $testEventCode);
        $problems = [...$this->stageProblems($destination->platform, $stages), ...$this->testEventCodeProblems($destination->platform, $testEventCode)];

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        $destination->forceFill(['stages' => $stages, 'send_values' => $sendValues, 'test_event_code' => $testEventCode])->save();

        return $destination;
    }

    /**
     * @throws ValidationException
     */
    public function replaceSecret(ConversionDestination $destination, string $secret): ConversionDestination
    {
        $secret = trim($secret);
        $problems = $this->accountProblems($destination->platform, $destination->account_id, $secret);

        if ($problems !== []) {
            throw ValidationException::withMessages(['secret' => $problems['secret'] ?? reset($problems)]);
        }

        $destination->forceFill(['secret' => $secret])->save();
        $this->alerts->resolve('conversions.token_invalid.'.$destination->getKey(), 'A new secret was saved.');

        return $destination;
    }

    /**
     * Switching off cancels the conversions still waiting to be sent.
     *
     * @return int how many waiting conversions were cancelled
     */
    public function setActive(ConversionDestination $destination, bool $active): int
    {
        $destination->forceFill(['is_active' => $active])->save();

        if ($active) {
            return 0;
        }

        return OutboundDelivery::query()
            ->where('idempotency_key', 'like', $destination->deliveryKeyPrefix().'%')
            ->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Retrying])
            ->update([
                'status' => DeliveryStatus::Cancelled,
                'last_error' => 'Cancelled: reporting to '.$destination->label().' was switched off.',
                'next_attempt_at' => null,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Check the setup without reporting a real conversion. The result is
     * kept on the destination: null when nothing is wrong.
     *
     * @throws ValidationException
     */
    public function test(ConversionDestination $destination): ConversionDestination
    {
        $problem = match ($destination->platform) {
            ConversionPlatform::Ga4 => $this->testGa4($destination),
            ConversionPlatform::Meta => $this->testMeta($destination),
        };

        $destination->forceFill(['checked_at' => now(), 'last_error' => $problem === null ? null : Str::limit($problem, 500, '')])->save();

        return $destination;
    }

    /**
     * How the destination's conversions of the last 30 days went.
     *
     * @return array{sent: int, waiting: int, not_sent: int, failed: int}
     */
    public function summary(ConversionDestination $destination): array
    {
        $counts = OutboundDelivery::query()
            ->where('idempotency_key', 'like', $destination->deliveryKeyPrefix().'%')
            ->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $count = fn (DeliveryStatus ...$statuses): int => (int) collect($statuses)->sum(fn (DeliveryStatus $status): int => (int) ($counts[$status->value] ?? 0));

        return [
            'sent' => $count(DeliveryStatus::Delivered),
            'waiting' => $count(DeliveryStatus::Pending, DeliveryStatus::Retrying, DeliveryStatus::Sending),
            'not_sent' => $count(DeliveryStatus::Rejected, DeliveryStatus::Cancelled),
            'failed' => $count(DeliveryStatus::Failed),
        ];
    }

    /**
     * @param  array<string, ?string>  $stages
     * @return array<string, string>
     */
    public function stageProblems(ConversionPlatform $platform, array $stages): array
    {
        if ($stages === []) {
            return ['stages' => 'Choose at least one stage to report.'];
        }

        $problems = [];

        foreach ($stages as $stage => $name) {
            $problem = match ($platform) {
                ConversionPlatform::Ga4 => match (true) {
                    preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $name) !== 1 => 'GA4 event names are up to 40 letters, numbers and underscores, starting with a letter.',
                    in_array(Str::lower($name), self::Ga4ReservedNames, true) || preg_match('/^(firebase_|ga_|google_|gtag\.)/i', $name) === 1 => $name.' is kept by Google Analytics for its own events.',
                    default => null,
                },
                ConversionPlatform::Meta => preg_match('/^[A-Za-z][A-Za-z0-9_]{0,49}$/', $name) !== 1
                    ? 'Meta event names here are up to 50 letters, numbers and underscores, starting with a letter.'
                    : null,
            };

            if ($problem !== null) {
                $problems['stages.'.$stage] = $problem;
            }
        }

        return $problems;
    }

    private function testGa4(ConversionDestination $destination): ?string
    {
        $events = array_map(
            fn (string $name): array => ['name' => $name, 'params' => ['lead_source' => 'FLI setup check']],
            array_slice(array_values((array) $destination->stages), 0, 25),
        );
        $answer = $this->ga4->validate($destination, [
            'client_id' => '1234567890.1234567890',
            'validation_behavior' => 'ENFORCE_RECOMMENDATIONS',
            'events' => $events,
        ]);

        if (is_string($answer)) {
            return 'Could not ask Google Analytics: '.$answer;
        }

        return $answer === [] ? null : 'Google Analytics found: '.implode(' ', $answer);
    }

    /**
     * @throws ValidationException
     */
    private function testMeta(ConversionDestination $destination): ?string
    {
        if ($destination->test_event_code === null) {
            throw ValidationException::withMessages(['test_event_code' => 'Add the test event code from Events Manager (Test events tab) first, so the test does not count as a real conversion.']);
        }

        $stage = collect(ConversionStage::cases())->first(fn (ConversionStage $stage): bool => $destination->eventFor($stage) !== null) ?? ConversionStage::Received;
        $now = CarbonImmutable::now();
        $answer = $this->meta->send(new ConversionEvent(
            destination: $destination,
            stage: $stage,
            eventName: (string) ($destination->eventFor($stage) ?? 'Lead'),
            eventId: 'fli-test-'.Str::lower((string) Str::ulid()),
            occurredAt: $now,
            leadReceivedAt: $now,
            leadKey: 'fli-test-'.$destination->getKey(),
        ), $destination->test_event_code);

        return $answer->status === DeliveryStatus::Delivered ? null : (string) $answer->error;
    }

    private function accountId(ConversionPlatform $platform, string $accountId): string
    {
        $accountId = trim($accountId);

        return $platform === ConversionPlatform::Ga4 ? Str::upper($accountId) : $accountId;
    }

    /**
     * @param  array<string, ?string>  $stages
     * @return array<string, string>
     */
    private function stages(array $stages): array
    {
        $clean = [];

        foreach (ConversionStage::cases() as $stage) {
            $name = trim((string) ($stages[$stage->value] ?? ''));

            if ($name !== '') {
                $clean[$stage->value] = $name;
            }
        }

        return $clean;
    }

    private function testEventCode(ConversionPlatform $platform, ?string $code): ?string
    {
        $code = trim((string) $code);

        return $platform === ConversionPlatform::Meta && $code !== '' ? $code : null;
    }

    /**
     * @return array<string, string>
     */
    private function accountProblems(ConversionPlatform $platform, string $accountId, string $secret): array
    {
        return array_filter(match ($platform) {
            ConversionPlatform::Ga4 => [
                'account_id' => preg_match('/^G-[A-Z0-9]{4,20}$/', $accountId) !== 1 ? 'The measurement ID is in the GA4 web data stream\'s details, such as G-ABC123DEF4.' : null,
                'secret' => preg_match('/^[A-Za-z0-9_-]{8,100}$/', $secret) !== 1 ? 'Create a Measurement Protocol API secret in the data stream and paste it here.' : null,
            ],
            ConversionPlatform::Meta => [
                'account_id' => preg_match('/^\d{5,20}$/', $accountId) !== 1 ? 'The dataset (Pixel) ID is the number Events Manager shows for the dataset.' : null,
                'secret' => $secret === '' || mb_strlen($secret) > 2000 || preg_match('/\s/', $secret) === 1 ? 'Paste the Conversions API access token generated for this dataset in Events Manager.' : null,
            ],
        });
    }

    /**
     * @return array<string, string>
     */
    private function testEventCodeProblems(ConversionPlatform $platform, ?string $code): array
    {
        return $platform === ConversionPlatform::Meta && $code !== null && preg_match('/^[A-Za-z0-9]{4,40}$/', $code) !== 1
            ? ['test_event_code' => 'The test event code is shown in Events Manager\'s Test events tab, such as TEST12345.']
            : [];
    }
}
