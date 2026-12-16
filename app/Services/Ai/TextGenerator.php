<?php

namespace App\Services\Ai;

/**
 * A language model that writes drafts for a member to review. Each
 * implementation talks to one provider; nothing else in the application
 * knows which provider it is. Features go through AiAssistant, never
 * through a generator directly.
 */
interface TextGenerator
{
    /**
     * The provider's short name, kept with each usage record.
     */
    public function provider(): string;

    /**
     * Whether this server is set up to reach the provider.
     */
    public function isConfigured(): bool;

    /**
     * @throws AiDraftFailed when no usable draft comes back
     */
    public function generate(AiPrompt $prompt): AiReply;
}
