<?php

use App\Support\ClickIdentifiers;

it('keeps each identifier only in the form its platform gives it', function (string $key, string $value, ?string $kept) {
    expect(ClickIdentifiers::clean($key, $value))->toBe($kept);
})->with([
    'a gclid' => ['gclid', ' Cj0KCQiA1234567890abcdef ', 'Cj0KCQiA1234567890abcdef'],
    'a gclid with a space inside' => ['gclid', 'Cj0KCQiA 1234567890', null],
    'a gclid too short' => ['gclid', 'Cj0KCQ', null],
    'an fbclid' => ['fbclid', 'IwAR2xYz0123456789abc_DEF-ghi', 'IwAR2xYz0123456789abc_DEF-ghi'],
    'an fbc cookie' => ['fbc', 'fb.1.1765960000000.IwAR2xYz0123456789', 'fb.1.1765960000000.IwAR2xYz0123456789'],
    'an fbc cookie without its time' => ['fbc', 'fb.1.IwAR2xYz0123456789', null],
    'an fbp cookie' => ['fbp', 'fb.1.1765960000000.1234567890', 'fb.1.1765960000000.1234567890'],
    'an fbp cookie with letters in its number' => ['fbp', 'fb.1.1765960000000.12ab', null],
    'a GA4 client ID' => ['ga_client_id', '1234567890.1765960000', '1234567890.1765960000'],
    'the whole _ga cookie' => ['ga_client_id', 'GA1.1.1234567890.1765960000', '1234567890.1765960000'],
    'a GA4 client ID that is not one' => ['ga_client_id', 'abc.def', null],
    'an identifier FLI does not know' => ['msclkid', 'abcdefghijkl', null],
]);

it('moves the identifiers out of the attribution, taking from the landing page only those not given', function () {
    $attribution = ClickIdentifiers::extract([
        'utm_source' => 'google',
        'page_url' => 'https://www.example.com/home-loan?gclid=Cj0KCQiA_from_the_url&fbclid=IwAR2_from_the_url_1&utm_source=google',
        'gclid' => 'Cj0KCQiA_given_by_sender',
        'fbp' => 'not a cookie',
    ]);

    expect($attribution)->toBe([
        'utm_source' => 'google',
        'page_url' => 'https://www.example.com/home-loan?gclid=Cj0KCQiA_from_the_url&fbclid=IwAR2_from_the_url_1&utm_source=google',
        'click_ids' => ['gclid' => 'Cj0KCQiA_given_by_sender', 'fbclid' => 'IwAR2_from_the_url_1'],
    ]);
});

it('reads from the landing page only the identifiers ad platforms add to its address', function () {
    expect(ClickIdentifiers::fromUrl('https://www.example.com/apply?fbp=fb.1.1765960000000.1234567890&ga_client_id=1234567890.1765960000&wbraid=WbRaId_1234567890'))
        ->toBe(['wbraid' => 'WbRaId_1234567890']);
});

it('adds nothing when no identifier came with the lead', function (?string $pageUrl) {
    expect(ClickIdentifiers::extract(['utm_source' => 'google', 'page_url' => $pageUrl]))
        ->toBe(['utm_source' => 'google', 'page_url' => $pageUrl]);
})->with([
    'no landing page' => [null],
    'a landing page without a query' => ['https://www.example.com/home-loan'],
    'a landing page with other parameters' => ['https://www.example.com/home-loan?utm_source=google&ref=abc'],
]);
