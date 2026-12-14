<?php

namespace App\Services\Distribution;

class SecureRandomSource implements RandomSource
{
    public function fraction(): float
    {
        return random_int(0, PHP_INT_MAX - 1) / PHP_INT_MAX;
    }
}
