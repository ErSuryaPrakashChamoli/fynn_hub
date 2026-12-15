<?php

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('sends the security headers on panel pages and API answers', function (string $uri) {
    $this->get($uri)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'; object-src 'none'; base-uri 'self'")
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'sign-in page' => '/admin/login',
    'API' => '/api/v1/ping',
]);

it('asks browsers to keep to HTTPS only over HTTPS', function () {
    $this->get('https://localhost/admin/login')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});
