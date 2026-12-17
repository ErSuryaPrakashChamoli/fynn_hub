<?php

use App\Support\WorkingDays;
use Carbon\CarbonImmutable;

it('counts turnaround in working days, past weekends', function (string $from, int $days, string $expected) {
    expect(WorkingDays::add(CarbonImmutable::parse($from), $days)->format('D Y-m-d H:i'))->toBe($expected);
})->with([
    'Wednesday, three days' => ['2026-12-16 10:00', 3, 'Mon 2026-12-21 10:00'],
    'Friday, one day' => ['2026-12-18 10:00', 1, 'Mon 2026-12-21 10:00'],
    'Monday, five days' => ['2026-12-14 10:00', 5, 'Mon 2026-12-21 10:00'],
    'Saturday, counted from Monday' => ['2026-12-19 15:00', 2, 'Wed 2026-12-23 00:00'],
    'Sunday, no days' => ['2026-12-20 15:00', 0, 'Mon 2026-12-21 00:00'],
]);
