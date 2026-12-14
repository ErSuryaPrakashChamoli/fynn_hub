<?php

namespace App\Services\Distribution\Factors;

/**
 * The factors a weighted policy may use.
 */
class FactorRegistry
{
    /**
     * @var list<class-string<PerformanceFactor>>
     */
    public const array Factors = [
        ConversionRateFactor::class,
        ApprovalRateFactor::class,
        CapacityHeadroomFactor::class,
        LmsRatingFactor::class,
    ];

    /**
     * @return array<string, PerformanceFactor>
     */
    public function all(): array
    {
        $factors = [];

        foreach (self::Factors as $class) {
            $factor = app($class);
            $factors[$factor->key()] = $factor;
        }

        return $factors;
    }

    public function get(string $key): ?PerformanceFactor
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return array_map(fn (PerformanceFactor $factor): string => $factor->label(), $this->all());
    }
}
