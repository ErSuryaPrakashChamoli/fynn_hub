<?php

use App\Services\Marketing\LinkTracker;

it('finds the links written in plain text, leaving punctuation and unmatched brackets as text', function (string $text, array $links) {
    $segments = LinkTracker::segments($text);

    expect(array_values(array_filter(array_column($segments, 'url'))))->toBe($links)
        ->and(implode('', array_column($segments, 'text')))->toBe($text);
})->with([
    'a sentence ending in a link' => ['Apply at https://fynnedge.example/apply.', ['https://fynnedge.example/apply']],
    'a query string' => ['Rates: https://fynnedge.example/rates?city=Pune&term=20, today', ['https://fynnedge.example/rates?city=Pune&term=20']],
    'a link in brackets' => ['(see https://fynnedge.example/faq)', ['https://fynnedge.example/faq']],
    'brackets in the link' => ['https://en.wikipedia.example/wiki/Loan_(finance)', ['https://en.wikipedia.example/wiki/Loan_(finance)']],
    'two links on two lines' => ["https://a.example/one\nhttps://b.example/two!", ['https://a.example/one', 'https://b.example/two']],
    'no host' => ['Visit https:// soon', []],
    'other schemes' => ['javascript:alert(1) and ftp://files.example/x', []],
    'no links' => ['Hello Asha, your reference is FH-26-000777.', []],
]);

it('accepts only web addresses with a host for redirects', function (string $url, bool $accepted) {
    expect(LinkTracker::isLink($url))->toBe($accepted);
})->with([
    ['https://fynnedge.example/apply', true],
    ['http://fynnedge.example', true],
    ['javascript:alert(1)', false],
    ['//fynnedge.example/apply', false],
    ['https://', false],
    ['data:text/html,hello', false],
]);
