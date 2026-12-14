<?php

namespace App\Services\Simulation;

use App\Enums\ApiClientKind;
use App\Models\LeadSource;
use App\Services\Security\ApiClientIssuer;
use App\Services\Security\IssuedCredentials;
use App\Services\Security\RequestSigner;
use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * SIMULATION ONLY. Sends signed requests to FynnHub's own API through the
 * full HTTP stack (middleware, signature checks, inbox) as if they came from
 * the website or the LMS, using a temporary API client that is deleted
 * afterwards. It proves FynnHub's side of a contract, not the other system.
 */
class LocalApiSimulator
{
    public function __construct(private ApiClientIssuer $issuer, private Kernel $kernel) {}

    /**
     * @template TResult
     *
     * @param  Closure(IssuedCredentials): TResult  $callback
     * @return TResult
     */
    public function asTemporaryClient(ApiClientKind $kind, ?LeadSource $source, Closure $callback): mixed
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Simulations are disabled in production.');
        }

        $credentials = $this->issuer->issue('Simulator ('.$kind->value.', temporary)', $kind, $source);

        try {
            return $callback($credentials);
        } finally {
            $credentials->client->delete();
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @return array{status: int, body: mixed}
     */
    public function send(IssuedCredentials $credentials, string $method, string $uri, array $payload, array $headers = []): array
    {
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'];

        $all = ['Authorization' => 'Bearer '.$credentials->plainKey, ...RequestSigner::headers((string) $credentials->plainSecret, $method, $uri, $body), ...$headers];

        foreach ($all as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $response = $this->kernel->handle(Request::create($uri, $method, [], [], [], $server, $body));

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }
}
