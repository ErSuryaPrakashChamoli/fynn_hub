<?php

namespace App\Services\Distribution;

/**
 * Where weighted draws get their randomness, so tests and simulations can
 * fix it.
 */
interface RandomSource
{
    /**
     * A number in [0, 1).
     */
    public function fraction(): float;
}
