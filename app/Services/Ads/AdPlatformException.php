<?php

namespace App\Services\Ads;

use RuntimeException;

/**
 * An ad platform refused or could not answer a sign-in or token request.
 * The message is meant for the member; `temporary` says whether trying
 * again later may work.
 */
class AdPlatformException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $temporary = false)
    {
        parent::__construct($message);
    }
}
