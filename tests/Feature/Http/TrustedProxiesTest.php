<?php

use App\Enums\ApiClientKind;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->website = issueApiClient(ApiClientKind::Website, allowedIps: ['203.0.113.9']);
});

it('sees requests from the proxy itself while no proxy is trusted', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5']);

    signedRequest($this->website, 'GET', '/api/v1/ping', headers: ['X-Forwarded-For' => '203.0.113.9'])->assertForbidden();
});

it('believes forwarded addresses only from the configured proxies', function (string $trusted) {
    config(['fynnhub.security.trusted_proxies' => $trusted]);
    AppServiceProvider::trustConfiguredProxies();

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5']);
    signedRequest($this->website, 'GET', '/api/v1/ping', headers: ['X-Forwarded-For' => '203.0.113.9'])->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50']);
    signedRequest($this->website, 'GET', '/api/v1/ping', headers: ['X-Forwarded-For' => '203.0.113.9'])->assertForbidden();
})->with([
    'one address' => '10.0.0.5',
    'a range among others' => '172.16.0.1, 10.0.0.0/8',
]);
