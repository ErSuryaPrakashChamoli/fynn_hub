<?php

namespace App\Services\Distribution;

use InvalidArgumentException;

/**
 * The weighted distribution formula:
 *
 *   S_i = Σ_j (w_j × x_ij) / 100        x_ij ∈ [0, 100], Σ_j w_j = 100
 *   A_i = max(S_i, S_min)^γ × L_i × R_i
 *   P_i = A_i / Σ_k A_k × 100
 *
 * Pure arithmetic, no I/O, so every number in a decision can be checked.
 */
class WeightedScorer
{
    /**
     * @param  array<string, array<string, float>>  $factorValues  x_ij per candidate ID and factor key
     * @param  array<string, int|float>  $weights  w_j per factor key, summing to exactly 100
     * @param  array<string, float>  $workload  L_i per candidate ID (0–1)
     * @param  array<string, float>  $rampUp  R_i per candidate ID (0–1)
     * @return array<string, array{score: float, adjusted: float, probability: float}>
     */
    public function score(array $factorValues, array $weights, float $minimumScore, float $gamma, array $workload, array $rampUp): array
    {
        self::assertValidWeights($weights);

        if ($gamma <= 0) {
            throw new InvalidArgumentException('γ must be greater than 0.');
        }

        if ($minimumScore < 0 || $minimumScore > 100) {
            throw new InvalidArgumentException('S_min must be between 0 and 100.');
        }

        $results = [];

        foreach ($factorValues as $candidateId => $values) {
            $score = 0.0;

            foreach ($weights as $factor => $weight) {
                $value = (float) ($values[$factor] ?? 0.0);

                if ($value < 0 || $value > 100) {
                    throw new InvalidArgumentException("Factor {$factor} for {$candidateId} must be between 0 and 100.");
                }

                $score += $weight * $value;
            }

            $score /= 100;
            $adjusted = max($score, $minimumScore) ** $gamma * ($workload[$candidateId] ?? 1.0) * ($rampUp[$candidateId] ?? 1.0);

            $results[(string) $candidateId] = ['score' => $score, 'adjusted' => $adjusted, 'probability' => 0.0];
        }

        $total = array_sum(array_column($results, 'adjusted'));

        foreach ($results as $candidateId => $result) {
            $results[$candidateId]['probability'] = $total > 0 ? $result['adjusted'] / $total * 100 : 0.0;
        }

        return $results;
    }

    /**
     * Weights are whole numbers from 0 to 100 that add up to exactly 100.
     *
     * @param  array<string, mixed>  $weights
     */
    public static function assertValidWeights(array $weights): void
    {
        if ($weights === []) {
            throw new InvalidArgumentException('Choose at least one factor.');
        }

        foreach ($weights as $factor => $weight) {
            if (! is_int($weight) && ! (is_numeric($weight) && (float) $weight === floor((float) $weight))) {
                throw new InvalidArgumentException("The weight of {$factor} must be a whole number.");
            }

            if ((int) $weight < 0 || (int) $weight > 100) {
                throw new InvalidArgumentException("The weight of {$factor} must be between 0 and 100.");
            }
        }

        if (array_sum(array_map(intval(...), $weights)) !== 100) {
            throw new InvalidArgumentException('The weights must add up to exactly 100%.');
        }
    }
}
