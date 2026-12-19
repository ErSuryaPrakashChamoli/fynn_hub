<?php

use Anthropic\Client;
use App\Enums\AiOutcome;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiPrompt;
use App\Services\Ai\AnthropicTextGenerator;
use App\Services\Ai\DisabledTextGenerator;
use App\Services\Ai\TextGenerator;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A generator whose HTTP calls are answered by the given responses; the
 * requests it sends are added to $sent.
 *
 * @param  list<Response>  $responses
 * @param  array<int, array{request: RequestInterface}>  $sent
 */
function anthropicAnswering(array $responses, array &$sent, bool $refusalFallback = true): AnthropicTextGenerator
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    $client = new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0], openTelemetry: false);

    return new AnthropicTextGenerator($client, 'claude-opus-5-5', 'low', 16000, $refusalFallback);
}

/**
 * A Messages API response with the given content, stop reason and usage.
 *
 * @param  list<array<string, mixed>>  $content
 */
function anthropicMessage(array $content, string $stopReason = 'end_turn', int $input = 512, int $output = 96, string $model = 'claude-opus-5-5'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_01',
        'type' => 'message',
        'role' => 'assistant',
        'model' => $model,
        'content' => $content,
        'container' => null,
        'context_management' => null,
        'stop_reason' => $stopReason,
        'stop_sequence' => null,
        'stop_details' => $stopReason === 'refusal' ? ['type' => 'refusal', 'category' => null, 'explanation' => null] : null,
        'usage' => [
            'input_tokens' => $input,
            'output_tokens' => $output,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens' => 0,
            'cache_creation' => null,
            'server_tool_use' => null,
            'service_tier' => 'standard',
            'inference_geo' => null,
            'iterations' => null,
        ],
    ]));
}

it('asks Claude through the Messages API with the instructions, the input, low effort and the refusal fallback', function () {
    $sent = [];
    $generator = anthropicAnswering([anthropicMessage([
        ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
        ['type' => 'text', 'text' => '  Thank you, Ravi. We are sorry for the wait.  '],
    ])], $sent);

    $reply = $generator->generate(new AiPrompt('You write replies.', 'Rating: 2 out of 5'));

    expect($reply)
        ->text->toBe('Thank you, Ravi. We are sorry for the wait.')
        ->model->toBe('claude-opus-5-5')
        ->inputTokens->toBe(512)
        ->outputTokens->toBe(96);

    $request = $sent[0]['request'];
    $body = json_decode((string) $request->getBody(), true);

    expect($request->getMethod())->toBe('POST')
        ->and($request->getUri()->getPath())->toBe('/v1/messages')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-key')
        ->and($request->getHeaderLine('anthropic-version'))->not->toBeEmpty()
        ->and($request->getHeaderLine('anthropic-beta'))->toContain(AnthropicTextGenerator::RefusalFallbackBeta)
        ->and($body)->toMatchArray([
            'model' => 'claude-opus-5-5',
            'max_tokens' => 16000,
            'system' => 'You write replies.',
            'messages' => [['role' => 'user', 'content' => 'Rating: 2 out of 5']],
            'output_config' => ['effort' => 'low'],
            'fallbacks' => 'default',
        ])
        ->and($body)->not->toHaveKey('thinking');
});

it('asks for data in the shape of the prompt\'s schema', function () {
    $sent = [];
    $schema = ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title'], 'additionalProperties' => false];
    $reply = anthropicAnswering([anthropicMessage([['type' => 'text', 'text' => '{"title":"EMI explained"}']])], $sent)
        ->generate(new AiPrompt('You suggest ideas.', 'Client: Acme', $schema));

    expect($reply->text)->toBe('{"title":"EMI explained"}')
        ->and(json_decode((string) $sent[0]['request']->getBody(), true)['output_config'])->toBe(['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]]);
});

it('leaves the refusal fallback out when it is switched off', function () {
    $sent = [];
    anthropicAnswering([anthropicMessage([['type' => 'text', 'text' => 'Thanks!']])], $sent, refusalFallback: false)
        ->generate(new AiPrompt('You write replies.', 'Great service'));

    expect(json_decode((string) $sent[0]['request']->getBody(), true))->not->toHaveKey('fallbacks')
        ->and($sent[0]['request']->getHeaderLine('anthropic-beta'))->not->toContain(AnthropicTextGenerator::RefusalFallbackBeta);
});

it('turns a refusal, a cut-off answer or an error into a reason a member can read', function (Response $response, AiOutcome $outcome, string $message, int $input, int $output) {
    $sent = [];

    try {
        anthropicAnswering([$response], $sent)->generate(new AiPrompt('You write replies.', 'Review text'));
        $this->fail('No failure was reported.');
    } catch (AiDraftFailed $failure) {
        expect($failure)
            ->outcome->toBe($outcome)
            ->getMessage()->toBe($message)
            ->inputTokens->toBe($input)
            ->outputTokens->toBe($output);
    }
})->with([
    'refused' => [fn () => anthropicMessage([], 'refusal', 700, 12), AiOutcome::Refused, 'The AI declined to draft this. Write it yourself.', 700, 12],
    'cut off' => [fn () => anthropicMessage([['type' => 'text', 'text' => 'Thank you for']], 'max_tokens', 600, 16000), AiOutcome::Incomplete, 'The AI did not finish the draft. Try again, or write it yourself.', 600, 16000],
    'no text' => [fn () => anthropicMessage([['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']]), AiOutcome::Incomplete, 'The AI did not finish the draft. Try again, or write it yourself.', 512, 96],
    'rate limited' => [fn () => new Response(429, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"rate_limit_error","message":"Slow down"}}'), AiOutcome::Busy, 'The AI service is busy. Try again in a minute.', 0, 0],
    'overloaded' => [fn () => new Response(529, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}'), AiOutcome::Busy, 'The AI service is busy. Try again in a minute.', 0, 0],
    'bad key' => [fn () => new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}'), AiOutcome::Failed, 'The AI service did not accept this server\'s key. Tell your administrator.', 0, 0],
    'bad request' => [fn () => new Response(400, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"invalid_request_error","message":"Bad effort"}}'), AiOutcome::Failed, 'The AI service could not write a draft. Write it yourself or try again later.', 0, 0],
]);

it('uses Claude only when the driver is anthropic and a key is set', function (string $driver, string $key, string $expected) {
    config(['fynnhub.ai.driver' => $driver, 'fynnhub.ai.anthropic.api_key' => $key]);

    expect(app(TextGenerator::class))->toBeInstanceOf($expected);
})->with([
    'off' => ['none', 'test-key', DisabledTextGenerator::class],
    'no key' => ['anthropic', '', DisabledTextGenerator::class],
    'anthropic' => ['anthropic', 'test-key', AnthropicTextGenerator::class],
]);
