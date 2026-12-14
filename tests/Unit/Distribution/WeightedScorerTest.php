<?php

use App\Services\Distribution\WeightedScorer;

it('scores, adjusts and shares the probability by the documented formula', function () {
    $scores = (new WeightedScorer)->score(
        factorValues: [
            'ana' => ['conversion_rate' => 80, 'approval_rate' => 60],
            'ben' => ['conversion_rate' => 40, 'approval_rate' => 20],
            'cai' => ['conversion_rate' => 0, 'approval_rate' => 5],
        ],
        weights: ['conversion_rate' => 70, 'approval_rate' => 30],
        minimumScore: 10,
        gamma: 2,
        workload: ['ana' => 0.5, 'ben' => 1.0, 'cai' => 1.0],
        rampUp: ['ana' => 1.0, 'ben' => 0.25, 'cai' => 1.0],
    );

    // S = Σ(w×x)/100; A = max(S, S_min)^γ × L × R; P = A / ΣA × 100.
    expect($scores['ana']['score'])->toEqualWithDelta(74.0, 1e-9)
        ->and($scores['ana']['adjusted'])->toEqualWithDelta(2738.0, 1e-9)
        ->and($scores['ben']['score'])->toEqualWithDelta(34.0, 1e-9)
        ->and($scores['ben']['adjusted'])->toEqualWithDelta(289.0, 1e-9)
        ->and($scores['cai']['score'])->toEqualWithDelta(1.5, 1e-9)
        ->and($scores['cai']['adjusted'])->toEqualWithDelta(100.0, 1e-9)
        ->and($scores['ana']['probability'])->toEqualWithDelta(2738 / 3127 * 100, 1e-9)
        ->and($scores['ben']['probability'])->toEqualWithDelta(289 / 3127 * 100, 1e-9)
        ->and($scores['cai']['probability'])->toEqualWithDelta(100 / 3127 * 100, 1e-9)
        ->and(array_sum(array_column($scores, 'probability')))->toEqualWithDelta(100.0, 1e-9);
});

it('gives nobody a chance when every adjusted score is zero', function () {
    $scores = (new WeightedScorer)->score(
        factorValues: ['ana' => ['lms_rating' => 90]],
        weights: ['lms_rating' => 100],
        minimumScore: 10,
        gamma: 1,
        workload: ['ana' => 0.0],
        rampUp: ['ana' => 1.0],
    );

    expect($scores['ana']['probability'])->toBe(0.0);
});

it('accepts whole-number weights that add up to exactly 100', function () {
    WeightedScorer::assertValidWeights(['conversion_rate' => 55, 'approval_rate' => 45, 'lms_rating' => 0]);

    expect(true)->toBeTrue();
});

it('refuses weights that are not whole percentages adding up to 100', function (array $weights, string $message) {
    expect(fn () => WeightedScorer::assertValidWeights($weights))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'sum of 99' => [['conversion_rate' => 60, 'approval_rate' => 39], 'The weights must add up to exactly 100%.'],
    'sum of 101' => [['conversion_rate' => 60, 'approval_rate' => 41], 'The weights must add up to exactly 100%.'],
    'a fraction' => [['conversion_rate' => 60.5, 'approval_rate' => 39.5], 'The weight of conversion_rate must be a whole number.'],
    'a negative weight' => [['conversion_rate' => 110, 'approval_rate' => -10], 'The weight of conversion_rate must be between 0 and 100.'],
    'no factor' => [[], 'Choose at least one factor.'],
]);

it('refuses a factor value outside 0 to 100', function () {
    expect(fn () => (new WeightedScorer)->score(['ana' => ['lms_rating' => 101]], ['lms_rating' => 100], 10, 1, [], []))
        ->toThrow(InvalidArgumentException::class, 'Factor lms_rating for ana must be between 0 and 100.');
});
