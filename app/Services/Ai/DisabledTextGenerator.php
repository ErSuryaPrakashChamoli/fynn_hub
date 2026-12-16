<?php

namespace App\Services\Ai;

/**
 * Used when no AI provider is set up (FLI_AI_DRIVER=none, or no key):
 * nothing is ever sent anywhere.
 */
class DisabledTextGenerator implements TextGenerator
{
    public function provider(): string
    {
        return 'none';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function generate(AiPrompt $prompt): AiReply
    {
        throw AiDraftFailed::notAvailable('AI drafting is not set up on this server.');
    }
}
