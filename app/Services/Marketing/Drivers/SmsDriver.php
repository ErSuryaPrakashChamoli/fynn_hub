<?php

namespace App\Services\Marketing\Drivers;

use App\Enums\MessageChannel;
use App\Models\MarketingMessage;
use App\Services\Marketing\RenderedMessage;
use App\Services\Marketing\Sms\SmsGateway;
use App\Services\Marketing\Sms\SmsRequest;
use App\Services\Marketing\Sms\SmsText;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Throwable;

/**
 * SMS to Indian mobile numbers through the connected DLT provider, with the
 * entity, header and content template every message was checked against.
 * Available only once a provider adapter is configured (O-10).
 */
class SmsDriver implements MessageDriver
{
    public function __construct(private Container $container) {}

    public function channel(): MessageChannel
    {
        return MessageChannel::Sms;
    }

    public function isAvailable(): bool
    {
        return $this->container->bound(SmsGateway::class);
    }

    public function send(MarketingMessage $message, string $address, RenderedMessage $content): DriverResult
    {
        if ($content->dlt === null) {
            return DriverResult::failed('Not sent: the message was not checked against its DLT registration.', retryable: false);
        }

        $digits = (string) preg_replace('/\D/', '', $address);
        $to = match (true) {
            strlen($digits) === 10 => '+91'.$digits,
            strlen($digits) === 12 && str_starts_with($digits, '91') => '+'.$digits,
            default => null,
        };

        if ($to === null) {
            return DriverResult::failed('Not sent: DLT SMS go only to Indian mobile numbers.', retryable: false);
        }

        try {
            return $this->container->make(SmsGateway::class)->send(new SmsRequest(
                to: $to,
                text: $content->body,
                dlt: $content->dlt,
                unicode: SmsText::needsUnicode($content->body),
                reference: (string) $message->getKey(),
            ));
        } catch (Throwable $exception) {
            report($exception);

            return DriverResult::failed(Str::limit(class_basename($exception).': '.$exception->getMessage(), 480, ''), retryable: true);
        }
    }
}
