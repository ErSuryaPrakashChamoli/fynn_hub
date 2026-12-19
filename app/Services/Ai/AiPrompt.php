<?php

namespace App\Services\Ai;

/**
 * What a feature asks for: standing instructions, and the input to work on
 * (which holds only the data the feature chose to send). With a JSON
 * schema the answer is data in that shape instead of text. The AI service
 * may keep schemas for a while, so none holds an organization's data.
 */
final readonly class AiPrompt
{
    /**
     * @param  array<string, mixed>|null  $schema
     */
    public function __construct(
        public string $instructions,
        public string $input,
        public ?array $schema = null,
    ) {}
}
