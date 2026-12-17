<?php

namespace App\Services\Marketing\Drivers;

use App\Enums\ConsentChannel;
use App\Enums\MessageChannel;
use App\Models\MarketingMessage;
use App\Models\WhatsAppNumber;
use App\Services\Consent\ConsentLedger;
use App\Services\Marketing\RenderedMessage;
use App\Services\Marketing\WhatsApp\WhatsAppGateway;
use App\Services\Marketing\WhatsApp\WhatsAppRequest;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Throwable;

/**
 * WhatsApp template messages to Indian mobile numbers from the client's
 * connected number. Available once the gateway is set up and the
 * organization has an active number. When WhatsApp refuses because the
 * person stopped marketing messages, that is recorded as their opt-out.
 */
class WhatsAppDriver implements MessageDriver
{
    public function __construct(private Container $container, private ConsentLedger $consent) {}

    public function channel(): MessageChannel
    {
        return MessageChannel::WhatsApp;
    }

    public function isAvailable(): bool
    {
        return $this->container->bound(WhatsAppGateway::class)
            && $this->container->make(WhatsAppGateway::class)->isConfigured()
            && WhatsAppNumber::query()->where('is_active', true)->exists();
    }

    public function send(MarketingMessage $message, string $address, RenderedMessage $content): DriverResult
    {
        if ($content->whatsApp === null) {
            return DriverResult::failed('Not sent: the message was not matched to an approved WhatsApp template.', retryable: false);
        }

        $digits = (string) preg_replace('/\D/', '', $address);
        $to = match (true) {
            strlen($digits) === 10 => '91'.$digits,
            strlen($digits) === 12 && str_starts_with($digits, '91') => $digits,
            default => null,
        };

        if ($to === null) {
            return DriverResult::failed('Not sent: WhatsApp messages go only to Indian mobile numbers.', retryable: false);
        }

        try {
            $result = $this->container->make(WhatsAppGateway::class)->send(new WhatsAppRequest($to, $content->whatsApp, (string) $message->getKey()));
        } catch (Throwable $exception) {
            report($exception);

            return DriverResult::failed(Str::limit(class_basename($exception).': '.$exception->getMessage(), 480, ''), retryable: true);
        }

        if ($result->optedOut && $message->contact !== null) {
            $this->consent->recordChannelOptOut($message->contact, $message->lead_id, ConsentChannel::WhatsApp, 'WhatsApp reported that the person stopped marketing messages', ['marketing_message_id' => $message->getKey()]);
        }

        return $result;
    }
}
