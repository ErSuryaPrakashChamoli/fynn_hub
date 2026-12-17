<?php

namespace App\Services\Conversions;

use App\Enums\DeliveryStatus;
use App\Services\Outbound\RemoteResponse;

/**
 * What became of one attempt to report a conversion. `Retrying` means try
 * again later, within the outbox's retry window.
 */
final readonly class ConversionAnswer
{
    public function __construct(
        public DeliveryStatus $status,
        public RemoteResponse $response,
        public ?string $error = null,
        public ?string $remoteId = null,
    ) {}

    public static function delivered(RemoteResponse $response, ?string $remoteId = null): self
    {
        return new self(DeliveryStatus::Delivered, $response, null, $remoteId);
    }

    public static function retry(RemoteResponse $response, string $error): self
    {
        return new self(DeliveryStatus::Retrying, $response, $error);
    }

    public static function rejected(string $error, ?RemoteResponse $response = null): self
    {
        return new self(DeliveryStatus::Rejected, $response ?? new RemoteResponse(null, error: $error), $error);
    }

    public static function failed(RemoteResponse $response, string $error): self
    {
        return new self(DeliveryStatus::Failed, $response, $error);
    }

    /**
     * Nothing was sent, and nothing will be.
     */
    public static function cancelled(string $error): self
    {
        return new self(DeliveryStatus::Cancelled, new RemoteResponse(null, error: $error), $error);
    }
}
