<?php

namespace App\Services\Security;

use App\Models\ApiClient;

/**
 * Credentials as issued: the plain API key and signing secret exist only here
 * and are shown to the administrator once.
 */
final readonly class IssuedCredentials
{
    public function __construct(
        public ApiClient $client,
        public ?string $plainKey,
        public ?string $plainSecret,
    ) {}
}
