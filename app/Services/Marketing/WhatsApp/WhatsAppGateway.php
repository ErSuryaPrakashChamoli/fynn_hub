<?php

namespace App\Services\Marketing\WhatsApp;

use App\Models\WhatsAppNumber;
use App\Services\Marketing\Drivers\DriverResult;

/**
 * Where WhatsApp messages go out: Meta's Cloud API (`CloudApiGateway`), or
 * a business solution provider's adapter if the owner chooses one (owner
 * action O-09). Named in `fynnhub.whatsapp.gateway`.
 */
interface WhatsAppGateway
{
    /**
     * Whether the platform's side is set up (for the Cloud API: the Meta
     * app's ID and secret).
     */
    public function isConfigured(): bool;

    public function send(WhatsAppRequest $request): DriverResult;

    /**
     * What the provider reports about a number now, or why it could not be
     * asked.
     *
     * @return array{display_phone_number: string|null, verified_name: string|null, quality_rating: string|null, connection_status: string|null}|string
     */
    public function check(WhatsAppNumber $number): array|string;
}
