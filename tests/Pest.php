<?php

use App\Enums\ApiClientKind;
use App\Models\LeadSource;
use App\Services\Security\ApiClientIssuer;
use App\Services\Security\IssuedCredentials;
use App\Services\Security\RequestSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Decode a JSON fixture from tests/Fixtures, replacing placeholder tokens.
 *
 * @param  array<string, string>  $replace
 * @return array<string, mixed>
 */
function jsonFixture(string $name, array $replace = []): array
{
    $json = file_get_contents(__DIR__.'/Fixtures/'.$name.'.json');

    return json_decode(strtr($json, $replace), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Issue a real API client with a plain key and signing secret.
 */
function issueApiClient(ApiClientKind $kind, ?LeadSource $source = null, bool $requireSignature = true, array $allowedIps = []): IssuedCredentials
{
    return app(ApiClientIssuer::class)->issue('Test '.$kind->value, $kind, $source, $requireSignature, $allowedIps);
}

/**
 * Send a request signed exactly as FynnEdge systems sign them.
 *
 * @param  array<string, mixed>|null  $payload
 * @param  array<string, string>  $headers
 */
function signedRequest(IssuedCredentials $credentials, string $method, string $uri, ?array $payload = null, array $headers = [], ?int $timestamp = null, bool $sign = true): TestResponse
{
    $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $signature = $sign
        ? RequestSigner::headers((string) $credentials->plainSecret, $method, $uri, $body, $timestamp)
        : [];

    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];

    foreach (['Authorization' => 'Bearer '.$credentials->plainKey, ...$signature, ...$headers] as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call($method, $uri, [], [], [], $server, $body);
}
