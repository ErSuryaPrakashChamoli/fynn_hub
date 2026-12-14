<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a lead's credit is shared between its touchpoints (its submissions,
 * oldest first). Every model gives each lead exactly 1.0 credit in total.
 */
enum AttributionModel: string implements HasLabel
{
    case FirstTouch = 'first_touch';
    case LastTouch = 'last_touch';
    case Linear = 'linear';
    case PositionBased = 'position_based';

    public function getLabel(): string
    {
        return match ($this) {
            self::FirstTouch => 'First touch',
            self::LastTouch => 'Last touch',
            self::Linear => 'Linear (equal shares)',
            self::PositionBased => 'Position-based (40 / 20 / 40)',
        };
    }

    /**
     * The share of credit for each of `$touches` touchpoints, oldest first.
     *
     * @return list<float>
     */
    public function weights(int $touches): array
    {
        if ($touches <= 0) {
            return [];
        }

        if ($touches === 1) {
            return [1.0];
        }

        return match ($this) {
            self::FirstTouch => [1.0, ...array_fill(0, $touches - 1, 0.0)],
            self::LastTouch => [...array_fill(0, $touches - 1, 0.0), 1.0],
            self::Linear => array_fill(0, $touches, 1 / $touches),
            self::PositionBased => $touches === 2
                ? [0.5, 0.5]
                : [0.4, ...array_fill(0, $touches - 2, 0.2 / ($touches - 2)), 0.4],
        };
    }
}
