<?php

namespace App\Services\Intake;

use App\Models\InboundMessage;
use Illuminate\Http\JsonResponse;

/**
 * The result of claiming an inbound request: either an inbox row to process,
 * or a response to return straight away (an idempotent replay, a conflict or
 * "still processing").
 */
final readonly class InboxClaim
{
    public function __construct(
        public ?InboundMessage $message,
        public ?JsonResponse $response = null,
    ) {}
}
