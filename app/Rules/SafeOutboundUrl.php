<?php

namespace App\Rules;

use App\Support\Security\OutboundUrlGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A URL that FynnHub may call on an organization's behalf.
 *
 * @see OutboundUrlGuard
 */
class SafeOutboundUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = OutboundUrlGuard::problem(is_string($value) ? $value : null);

        if ($problem !== null) {
            $fail($problem);
        }
    }
}
