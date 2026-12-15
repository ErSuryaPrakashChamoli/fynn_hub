<?php

use App\Support\Finance\Gstin;
use App\Support\Finance\GstStates;

it('accepts a GSTIN whose check character matches, however it is typed', function (string $gstin) {
    expect(Gstin::isValid($gstin))->toBeTrue()
        ->and(Gstin::stateCode($gstin))->toBe('27');
})->with(['27AAPFU0939F1ZV', '27aapfu0939f1zv', ' 27AAPFU 0939F1ZV ']);

it('refuses a GSTIN with a typo, an unknown state or the wrong shape', function (?string $gstin) {
    expect(Gstin::isValid($gstin))->toBeFalse()
        ->and(Gstin::stateCode($gstin))->toBeNull();
})->with([
    'wrong check character' => '27AAPFU0939F1ZW',
    'two characters swapped' => '27AAPFU0993F1ZV',
    'unknown state' => '99AAPFU0939F1ZV',
    'unknown state, with a matching check character' => '25AAPFU0939F1ZZ',
    'too short' => '27AAPFU0939F1Z',
    'empty' => null,
]);

it('reads state codes as two characters, whatever PHP made of them', function (mixed $value, ?string $code) {
    expect(GstStates::code($value))->toBe($code);
})->with([
    [27, '27'],
    ['7', '07'],
    ['07', '07'],
    ['25', null],
    [null, null],
    [['27'], null],
]);
