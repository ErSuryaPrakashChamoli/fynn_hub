<?php

namespace App\Services\Ai;

/**
 * What a feature asks for: standing instructions, and the input to work on
 * (which holds only the data the feature chose to send).
 */
final readonly class AiPrompt
{
    public function __construct(
        public string $instructions,
        public string $input,
    ) {}
}
