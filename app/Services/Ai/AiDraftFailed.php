<?php

namespace App\Services\Ai;

use App\Enums\AiOutcome;
use RuntimeException;
use Throwable;

/**
 * No usable draft came back. The message is safe to show to a member; the
 * provider's own error stays in the log. Without an outcome the request was
 * never sent (AI drafting is not available to the organization).
 */
class AiDraftFailed extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?AiOutcome $outcome = null,
        public readonly ?string $model = null,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function notAvailable(string $reason): self
    {
        return new self($reason);
    }
}
