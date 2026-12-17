<?php

namespace App\Services\Marketing\WhatsApp;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Models\WhatsAppNumber;
use App\Services\Marketing\Drivers\DriverResult;
use App\Services\Meta\MetaGraphClient;
use App\Services\Monitoring\AlertManager;
use Illuminate\Support\Str;

/**
 * WhatsApp through Meta's Cloud API: template messages sent from the
 * client's phone number ID with its access token. Meta answers with the
 * message ID (wamid) that its status webhooks later name.
 *
 * Retried: no answer, Meta's server errors, and the error codes Meta
 * documents as temporary or marks `is_transient`. Not retried: everything
 * else, such as a template that does not exist or does not match (132000
 * to 132016), a number that is not on WhatsApp (131026) or a person who
 * stopped marketing messages (131050, recorded as their opt-out).
 */
class CloudApiGateway implements WhatsAppGateway
{
    /**
     * Error codes Meta documents as temporary: rate and throughput limits,
     * service unavailable, temporary errors.
     *
     * @var list<int>
     */
    private const array TemporaryCodes = [2, 4, 80007, 130429, 131000, 131016, 131056, 133004];

    /**
     * The person stopped marketing messages from businesses on WhatsApp.
     */
    private const int StoppedMarketing = 131050;

    /**
     * The access token is invalid or expired.
     */
    private const int InvalidToken = 190;

    public function __construct(private MetaGraphClient $graph, private AlertManager $alerts) {}

    public function isConfigured(): bool
    {
        return $this->graph->isConfigured();
    }

    public function send(WhatsAppRequest $request): DriverResult
    {
        $message = $request->message;
        $template = ['name' => $message->template, 'language' => ['code' => $message->language]];

        if ($message->parameters !== []) {
            $template['components'] = [[
                'type' => 'body',
                'parameters' => array_map(
                    fn (array $parameter): array => $parameter['name'] === null
                        ? ['type' => 'text', 'text' => $parameter['text']]
                        : ['type' => 'text', 'parameter_name' => $parameter['name'], 'text' => $parameter['text']],
                    $message->parameters,
                ),
            ]];
        }

        $response = $this->graph->sendWhatsAppMessage($message->number->phone_number_id, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $request->to,
            'type' => 'template',
            'template' => $template,
        ], (string) $message->number->access_token);

        if ($response->successful()) {
            $id = $response->get('messages.0.id');

            return DriverResult::sent(is_string($id) && $id !== '' ? $id : null);
        }

        if ($response->status === null) {
            return DriverResult::failed((string) $response->error, retryable: true);
        }

        $code = MetaGraphClient::errorCode($response);
        $detail = $response->get('error.error_data.details') ?? $response->get('error.message') ?? 'no reason given';
        $error = 'WhatsApp refused the message'.($code !== null ? " ({$code})" : '').': '.Str::limit((string) $detail, 300);

        if ($code === self::InvalidToken || $response->status === 401) {
            $this->alerts->raise('whatsapp.token_invalid.'.$message->number->getKey(), AlertSeverity::Critical, 'The WhatsApp access token for '.$message->number->label().' is not valid', $error.' Connect the number again with a new token.', Integration::Meta);

            return DriverResult::failed($error, retryable: false);
        }

        $retryable = $response->status >= 500
            || in_array($code, self::TemporaryCodes, true)
            || $response->get('error.is_transient') === true;

        return DriverResult::failed($error, $retryable, optedOut: $code === self::StoppedMarketing);
    }

    public function check(WhatsAppNumber $number): array|string
    {
        $response = $this->graph->node($number->phone_number_id, 'display_phone_number,verified_name,quality_rating,status', (string) $number->access_token, 'whatsapp_number');

        if (! $response->successful()) {
            return (string) ($response->error ?? 'Meta did not answer.');
        }

        $text = fn (string $key, int $limit): ?string => is_string($response->get($key)) && $response->get($key) !== '' ? Str::limit((string) $response->get($key), $limit, '') : null;

        return [
            'display_phone_number' => $text('display_phone_number', 30),
            'verified_name' => $text('verified_name', 150),
            'quality_rating' => $text('quality_rating', 20),
            'connection_status' => $text('status', 30),
        ];
    }
}
