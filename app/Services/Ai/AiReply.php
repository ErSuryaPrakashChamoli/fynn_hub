<?php

namespace App\Services\Ai;

/**
 * A draft from the AI service, with the model that wrote it and what it
 * cost in tokens.
 */
final readonly class AiReply
{
    public function __construct(
        public string $text,
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
    ) {}
}
