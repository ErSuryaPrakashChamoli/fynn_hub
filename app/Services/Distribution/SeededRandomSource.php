<?php

namespace App\Services\Distribution;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Repeatable randomness for simulations and tests.
 */
class SeededRandomSource implements RandomSource
{
    private Randomizer $randomizer;

    public function __construct(int $seed)
    {
        $this->randomizer = new Randomizer(new Mt19937($seed));
    }

    public function fraction(): float
    {
        return $this->randomizer->nextFloat();
    }
}
