<?php

use App\Enums\AttributionModel;

it('shares one unit of credit between touchpoints, oldest first', function (AttributionModel $model, int $touches, array $weights) {
    expect($model->weights($touches))->toEqualWithDelta($weights, 0.0001)
        ->and(array_sum($model->weights($touches)))->toEqualWithDelta(1.0, 0.0001);
})->with([
    'first touch' => [AttributionModel::FirstTouch, 3, [1.0, 0.0, 0.0]],
    'last touch' => [AttributionModel::LastTouch, 3, [0.0, 0.0, 1.0]],
    'linear' => [AttributionModel::Linear, 4, [0.25, 0.25, 0.25, 0.25]],
    'position-based, two touches' => [AttributionModel::PositionBased, 2, [0.5, 0.5]],
    'position-based, four touches' => [AttributionModel::PositionBased, 4, [0.4, 0.1, 0.1, 0.4]],
    'a single touch' => [AttributionModel::PositionBased, 1, [1.0]],
]);

it('gives no weights when there is no touchpoint', function () {
    expect(AttributionModel::Linear->weights(0))->toBe([]);
});
