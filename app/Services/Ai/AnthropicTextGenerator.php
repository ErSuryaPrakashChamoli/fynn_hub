<?php

namespace App\Services\Ai;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Core\Exceptions\RequestTimeoutException;
use App\Enums\AiOutcome;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;

/**
 * Drafts through Anthropic's Messages API with the official SDK. Thinking
 * stays adaptive and the effort setting controls how much it does; replies
 * are short, so the token ceiling is only a safety net. When the model
 * declines a request, the API retries it on a fallback model chosen by the
 * kind of refusal (FLI_AI_REFUSAL_FALLBACK).
 */
class AnthropicTextGenerator implements TextGenerator
{
    public const string RefusalFallbackBeta = 'server-side-fallback-2026-07-01';

    public function __construct(
        private Client $client,
        private string $model,
        private string $effort,
        private int $maxTokens,
        private bool $refusalFallback,
    ) {}

    /**
     * The generator for this server's settings. The key is always passed
     * explicitly, so the SDK never falls back to credentials found in the
     * environment or a local sign-in profile. The HTTP timeout is set on
     * the transport because the SDK does not enforce one itself.
     *
     * @param  array{api_key: string, model: string, effort: string, max_tokens: int, timeout_seconds: int, max_retries: int, refusal_fallback: bool}  $config
     */
    public static function fromConfig(array $config): self
    {
        $client = new Client(
            apiKey: $config['api_key'],
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => $config['timeout_seconds'], 'connect_timeout' => 5]),
                'maxRetries' => $config['max_retries'],
            ],
            openTelemetry: false,
        );

        return new self($client, $config['model'], $config['effort'], $config['max_tokens'], $config['refusal_fallback']);
    }

    public function provider(): string
    {
        return 'anthropic';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function generate(AiPrompt $prompt): AiReply
    {
        try {
            $message = $this->client->beta->messages->create(
                maxTokens: $this->maxTokens,
                messages: [['role' => 'user', 'content' => $prompt->input]],
                model: $this->model,
                fallbacks: $this->refusalFallback ? 'default' : null,
                outputConfig: ['effort' => $this->effort, ...($prompt->schema === null ? [] : ['format' => ['type' => 'json_schema', 'schema' => $prompt->schema]])],
                system: $prompt->instructions,
                betas: $this->refusalFallback ? [self::RefusalFallbackBeta] : null,
            );
        } catch (RateLimitException|RequestTimeoutException|InternalServerException|APIConnectionException $exception) {
            Log::warning('AI request did not get through', ['provider' => 'anthropic', 'error' => $exception::class]);

            throw new AiDraftFailed('The AI service is busy. Try again in a minute.', AiOutcome::Busy, $this->model, previous: $exception);
        } catch (AuthenticationException|PermissionDeniedException $exception) {
            Log::error('The AI service refused this server\'s key', ['provider' => 'anthropic', 'status' => $exception->status]);

            throw new AiDraftFailed('The AI service did not accept this server\'s key. Tell your administrator.', AiOutcome::Failed, $this->model, previous: $exception);
        } catch (APIStatusException $exception) {
            Log::error('AI request failed', ['provider' => 'anthropic', 'status' => $exception->status, 'type' => $exception->getType()]);

            throw new AiDraftFailed('The AI service could not write a draft. Write it yourself or try again later.', AiOutcome::Failed, $this->model, previous: $exception);
        } catch (APIException $exception) {
            Log::error('AI request failed', ['provider' => 'anthropic', 'error' => $exception::class]);

            throw new AiDraftFailed('The AI service could not write a draft. Write it yourself or try again later.', AiOutcome::Failed, $this->model, previous: $exception);
        }

        return $this->reply($message);
    }

    private function reply(BetaMessage $message): AiReply
    {
        $input = $message->usage->inputTokens;
        $output = $message->usage->outputTokens;

        if ($message->stopReason === 'refusal') {
            throw new AiDraftFailed('The AI declined to draft this. Write it yourself.', AiOutcome::Refused, $message->model, $input, $output);
        }

        $text = '';

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        $text = trim($text);

        if ($message->stopReason === 'max_tokens' || $text === '') {
            throw new AiDraftFailed('The AI did not finish the draft. Try again, or write it yourself.', AiOutcome::Incomplete, $message->model, $input, $output);
        }

        return new AiReply($text, $message->model, $input, $output);
    }
}
