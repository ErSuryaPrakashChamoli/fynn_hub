<?php

use App\Services\Conversions\HashedIdentity;

it('normalises an email the way each platform documents before hashing it', function (string $email, string $forGoogle, string $forMeta) {
    expect(HashedIdentity::googleAnalyticsEmail($email))->toBe(hash('sha256', $forGoogle))
        ->and(HashedIdentity::metaEmail($email))->toBe(hash('sha256', $forMeta));
})->with([
    'a Gmail address' => [' Asha.Mehta@Gmail.com ', 'ashamehta@gmail.com', 'asha.mehta@gmail.com'],
    'a Googlemail address' => ['asha.mehta@googlemail.com', 'ashamehta@googlemail.com', 'asha.mehta@googlemail.com'],
    'another address' => ['Asha.Mehta@Example.co.in', 'asha.mehta@example.co.in', 'asha.mehta@example.co.in'],
]);

it('adds India\'s country code to a mobile number, with the plus sign only for Google', function () {
    expect(HashedIdentity::googlePhone('9876543210'))->toBe(hash('sha256', '+919876543210'))
        ->and(HashedIdentity::metaPhone('9876543210'))->toBe(hash('sha256', '919876543210'));
});
