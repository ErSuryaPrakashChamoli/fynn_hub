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

it('normalises an email as Google Ads documents: Gmail without dots or a plus suffix', function (string $email, string $normalised) {
    expect(HashedIdentity::googleAdsEmail($email))->toBe(hash('sha256', $normalised));
})->with([
    'a Gmail address with a suffix' => ['Cloudy.SanFrancisco+Shopping@gmail.com', 'cloudysanfrancisco@gmail.com'],
    'a Googlemail address' => ['asha.mehta+loans@googlemail.com', 'ashamehta@googlemail.com'],
    'another address keeps its dots and suffix' => ['User.Name+NYC@Example.com', 'user.name+nyc@example.com'],
    'spaces inside' => [' asha. mehta @example.com ', 'asha.mehta@example.com'],
]);
