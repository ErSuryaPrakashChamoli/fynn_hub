<?php

use App\Models\Organization;
use App\Support\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

/**
 * An organization in India working Monday to Saturday.
 *
 * @param  array<string, mixed>  $settings
 */
function workingOrganization(array $settings = []): Organization
{
    return Organization::factory()->create(['timezone' => 'Asia/Kolkata', 'settings' => [
        'working_hours' => ['days' => [1, 2, 3, 4, 5, 6], 'from' => '09:30', 'to' => '18:30'],
        ...$settings,
    ]]);
}

it('has working hours only once the days and both times are set', function (mixed $hours, ?array $expected) {
    expect(workingOrganization(['working_hours' => $hours])->workingHours())->toBe($expected);
})->with([
    'all set, days as the form gives them' => [['days' => ['6', '1'], 'from' => '09:30', 'to' => '18:30'], ['days' => [1, 6], 'from' => '09:30', 'to' => '18:30']],
    'nothing set' => [null, null],
    'no days' => [['days' => [], 'from' => '09:30', 'to' => '18:30'], null],
    'a day that does not exist' => [['days' => [8], 'from' => '09:30', 'to' => '18:30'], null],
    'no start' => [['days' => [1], 'from' => null, 'to' => '18:30'], null],
    'no end' => [['days' => [1], 'from' => '09:30', 'to' => ''], null],
    'no time between' => [['days' => [1], 'from' => '09:30', 'to' => '09:30'], null],
]);

it('works on its working days that are not holidays, in its own timezone', function (string $moment, bool $works) {
    $organization = workingOrganization(['holidays' => ['2026-12-25']]);

    expect($organization->isWorkingDay(CarbonImmutable::parse($moment, 'UTC')))->toBe($works);
})->with([
    'Saturday' => ['2026-12-19 06:00', true],
    'Sunday' => ['2026-12-20 06:00', false],
    'a Friday holiday' => ['2026-12-25 06:00', false],
    'still Sunday in UTC, already Monday in India' => ['2026-12-20 20:00', true],
]);

it('takes every day for a working day until it sets its working hours, unless told otherwise', function () {
    $organization = workingOrganization(['working_hours' => null]);
    $sunday = CarbonImmutable::parse('2026-12-20 12:00', 'Asia/Kolkata');

    expect($organization->isWorkingDay($sunday))->toBeTrue()
        ->and($organization->isWorkingDay($sunday, [1, 2, 3, 4, 5]))->toBeFalse();
});

it('counts turnaround in the organization\'s working days, without its holidays', function (array $settings, string $expected) {
    $friday = CarbonImmutable::parse('2026-12-18 10:00', 'Asia/Kolkata');

    expect(WorkingDays::add($friday, 2, workingOrganization($settings))->toDateString())->toBe($expected);
})->with([
    'working Saturdays' => [[], '2026-12-21'],
    'no working hours set: Monday to Friday' => [['working_hours' => null], '2026-12-22'],
    'a holiday on the Monday' => [['holidays' => ['2026-12-21']], '2026-12-22'],
]);

it('keeps its leads and loans in its own currency, the platform\'s until it chooses one', function (mixed $currency, string $expected) {
    expect(workingOrganization(['currency' => $currency])->currency())->toBe($expected);
})->with([
    'chosen' => ['AED', 'AED'],
    'not chosen' => [null, 'INR'],
    'not a currency' => ['rupees', 'INR'],
]);
