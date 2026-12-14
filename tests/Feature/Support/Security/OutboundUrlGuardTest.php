<?php

use App\Support\Security\OutboundUrlGuard;

beforeEach(function () {
    config(['fynnhub.integrations.allow_private_hosts' => false]);
});

it('blocks addresses inside the platform network', function (string $url) {
    expect(OutboundUrlGuard::allows($url))->toBeFalse();
})->with([
    'loopback' => 'https://127.0.0.1/api',
    'cloud metadata' => 'https://169.254.169.254/latest/meta-data',
    'private range' => 'https://10.0.0.5',
    'private range 192' => 'https://192.168.1.10',
    'IPv6 loopback' => 'https://[::1]/api',
    'localhost' => 'https://localhost/api',
    'internal name' => 'https://db.internal',
]);

it('requires HTTPS and refuses embedded credentials', function (string $url) {
    expect(OutboundUrlGuard::allows($url))->toBeFalse();
})->with([
    'plain http' => 'http://93.184.216.34/api',
    'user info' => 'https://user:pass@93.184.216.34/api',
    'other scheme' => 'ftp://93.184.216.34',
    'no host' => 'https:///api',
]);

it('allows a public HTTPS address', function () {
    expect(OutboundUrlGuard::allows('https://93.184.216.34/api/fynnhub/v1'))->toBeTrue();
});

it('allows private hosts when explicitly enabled for local development', function () {
    config(['fynnhub.integrations.allow_private_hosts' => true]);

    expect(OutboundUrlGuard::allows('http://localhost/mock/lms'))->toBeTrue()
        ->and(OutboundUrlGuard::allows('ftp://localhost'))->toBeFalse();
});
