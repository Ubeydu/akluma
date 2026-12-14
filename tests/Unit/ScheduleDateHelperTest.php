<?php

namespace Tests\Unit;

use App\Helpers\ScheduleDateHelper;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * @param  array<int, int>  $steps
 * @return array<int, string>
 */
function monthlyDates(string $start, array $steps, ?int $anchorDay = null): array
{
    return array_map(
        fn (int $step) => ScheduleDateHelper::occurrence(Carbon::parse($start), $step, 'months', $anchorDay)->toDateString(),
        $steps
    );
}

test('a monthly schedule without an anchor keeps its start day and recovers after a short month', function () {
    expect(monthlyDates('2027-01-31', [0, 1, 2, 3]))
        ->toBe(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30']);
});

test('a chosen 31st that first lands on 30 November recovers through the anchor day', function () {
    expect(monthlyDates('2026-11-30', [0, 1, 2, 3, 4], 31))
        ->toBe(['2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31']);
});

test('without the anchor the same clamped start would stay on the 30th', function () {
    expect(monthlyDates('2026-11-30', [1, 2], null))
        ->toBe(['2026-12-30', '2027-01-30']);
});

test('a chosen 29th lands on 29 February in a leap year', function () {
    expect(monthlyDates('2028-01-29', [0, 1, 2], 29))
        ->toBe(['2028-01-29', '2028-02-29', '2028-03-29']);
});

test('a chosen 29th lands on 28 February in a common year and returns to the 29th', function () {
    expect(monthlyDates('2027-01-29', [0, 1, 2], 29))
        ->toBe(['2027-01-29', '2027-02-28', '2027-03-29']);
});

/**
 * @param  array<int, int>  $steps
 * @return array<int, string>
 */
function twoWeekDates(Carbon $start, array $steps): array
{
    return array_map(
        fn (int $step) => ScheduleDateHelper::occurrence($start, $step, 'two_weeks')->toDateString(),
        $steps
    );
}

test('a two-week schedule steps 14 days at a time across a year end', function () {
    expect(twoWeekDates(Carbon::parse('2026-12-08'), [0, 1, 2, 3]))
        ->toBe(['2026-12-08', '2026-12-22', '2027-01-05', '2027-01-19']);
});

test('a two-week schedule keeps its calendar dates across a clock change', function () {
    // Clocks go back in Paris on Sunday 25 October 2026 and forward on Sunday 28 March 2027.
    expect(twoWeekDates(Carbon::parse('2026-10-16', 'Europe/Paris'), [0, 1, 2]))
        ->toBe(['2026-10-16', '2026-10-30', '2026-11-13'])
        ->and(twoWeekDates(Carbon::parse('2027-03-19', 'Europe/Paris'), [0, 1, 2]))
        ->toBe(['2027-03-19', '2027-04-02', '2027-04-16']);
});

test('a two-week schedule leaves its start date untouched', function () {
    $start = Carbon::parse('2026-11-17');

    ScheduleDateHelper::occurrence($start, 3, 'two_weeks');

    expect($start->toDateString())->toBe('2026-11-17');
});

test('the first chosen weekday is the next one strictly after today', function (int $weekday, string $expected) {
    // Thursday 8 October 2026
    $today = Carbon::parse('2026-10-08 15:00');

    expect(ScheduleDateHelper::firstChosenDayAfter($today, 'weeks', $weekday)->toDateString())->toBe($expected);
})->with([
    'Monday next week' => [1, '2026-10-12'],
    'Friday tomorrow' => [5, '2026-10-09'],
    'Sunday this week' => [7, '2026-10-11'],
    'today\'s own weekday means next week' => [4, '2026-10-15'],
]);

test('the first chosen day of the month is the next one strictly after today', function (string $today, int $day, string $expected) {
    expect(ScheduleDateHelper::firstChosenDayAfter(Carbon::parse($today), 'months', $day)->toDateString())->toBe($expected);
})->with([
    'later this month' => ['2026-10-08', 25, '2026-10-25'],
    'earlier in the month means next month' => ['2026-10-08', 3, '2026-11-03'],
    'today\'s own day means next month' => ['2026-10-08', 8, '2026-11-08'],
    'the 31st in a 30-day month' => ['2026-11-15', 31, '2026-11-30'],
    'the 31st on the last day of a 30-day month' => ['2026-11-30', 31, '2026-12-31'],
    'the 30th from late January' => ['2027-01-31', 30, '2027-02-28'],
]);

test('the first chosen day reads the calendar date of the today it is given', function () {
    // 20:00 UTC on 8 October is already 10:00 on 9 October in Kiritimati (UTC+14).
    $today = Carbon::parse('2026-10-08 20:00', 'UTC')->setTimezone('Pacific/Kiritimati');

    expect(ScheduleDateHelper::firstChosenDayAfter($today, 'months', 9)->toDateString())->toBe('2026-11-09')
        ->and(ScheduleDateHelper::firstChosenDayAfter($today, 'weeks', 5)->toDateString())->toBe('2026-10-16');
});

test('a chosen day outside its range is refused', function (string $periodType, int $day) {
    ScheduleDateHelper::firstChosenDayAfter(Carbon::parse('2026-10-08'), $periodType, $day);
})->with([
    'weekday 0' => ['weeks', 0],
    'weekday 8' => ['weeks', 8],
    'day of month 0' => ['months', 0],
    'day of month 32' => ['months', 32],
    'daily plans' => ['days', 1],
    'yearly plans' => ['years', 1],
])->throws(InvalidArgumentException::class);

test('occurrences are counted up to and including the last allowed date', function (string $start, string $last, string $periodType, ?int $anchorDay, int $expected) {
    expect(ScheduleDateHelper::occurrencesThrough(Carbon::parse($start), Carbon::parse($last), $periodType, $anchorDay))->toBe($expected);
})->with([
    'Mondays from 12 October to Saturday 20 March' => ['2026-10-12', '2027-03-20', 'weeks', null, 23],
    'the 25th from October to 20 March' => ['2026-10-25', '2027-03-20', 'months', 25, 5],
    'a last date on an occurrence counts' => ['2026-10-25', '2027-02-25', 'months', 25, 5],
    'a single occurrence' => ['2026-10-25', '2026-11-24', 'months', 25, 1],
    'a start after the last date gives none' => ['2026-10-16', '2026-10-13', 'weeks', null, 0],
    'a clamped 31st still counts February' => ['2026-11-30', '2027-02-28', 'months', 31, 4],
    'every second Tuesday from 17 November to 31 December' => ['2026-11-17', '2026-12-31', 'two_weeks', null, 4],
    'every second Friday from 20 November to 31 December' => ['2026-11-20', '2026-12-31', 'two_weeks', null, 3],
    'a two-week last date on an occurrence counts' => ['2026-11-17', '2026-12-29', 'two_weeks', null, 4],
]);

/**
 * @param  array<int, string>  $blockedPeriods
 * @return array<int, string>
 */
function datesAfterStrings(string $today, int $count, string $periodType, ?int $day = null, ?int $month = null, array $blockedPeriods = []): array
{
    return array_map(
        fn (Carbon $date) => $date->toDateString(),
        ScheduleDateHelper::datesAfter(Carbon::parse($today), $count, $periodType, $day, $month, $blockedPeriods)
    );
}

test('a period key is shared exactly by the dates of one period', function (string $date, string $periodType, string $expected) {
    expect(ScheduleDateHelper::periodKey(Carbon::parse($date), $periodType))->toBe($expected);
})->with([
    'a day' => ['2026-10-16', 'days', '2026-10-16'],
    'a Wednesday in the ISO week of Monday 19 October' => ['2026-10-21', 'weeks', '2026-43'],
    'the Friday 1 January 2027 still in ISO week 53 of 2026' => ['2027-01-01', 'weeks', '2026-53'],
    'a month' => ['2026-10-31', 'months', '2026-10'],
    'a year' => ['2028-02-29', 'years', '2028'],
]);

test('dates after today land on the saver\'s day and leave out blocked periods', function (string $today, int $count, string $periodType, ?int $day, ?int $month, array $blocked, array $expected) {
    expect(datesAfterStrings($today, $count, $periodType, $day, $month, $blocked))->toBe($expected);
})->with([
    'the 31st across February' => ['2026-12-15', 4, 'months', 31, null, [], ['2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31']],
    'the 31st in a leap February' => ['2028-01-15', 2, 'months', 31, null, [], ['2028-01-31', '2028-02-29']],
    'today on the month\'s last day starts next month' => ['2026-11-30', 2, 'months', 31, null, [], ['2026-12-31', '2027-01-31']],
    'today on the saver\'s day starts next month' => ['2026-10-16', 2, 'months', 16, null, [], ['2026-11-16', '2026-12-16']],
    'paid months are skipped' => ['2026-10-15', 3, 'months', 16, null, ['2026-11', '2026-12'], ['2026-10-16', '2027-01-16', '2027-02-16']],
    'a week paid on another weekday is skipped' => ['2026-10-15', 2, 'weeks', 1, null, ['2026-43'], ['2026-10-26', '2026-11-02']],
    'today on the saver\'s weekday starts next week' => ['2026-10-19', 2, 'weeks', 1, null, [], ['2026-10-26', '2026-11-02']],
    'daily starts tomorrow and skips paid days' => ['2026-10-15', 3, 'days', null, null, ['2026-10-17'], ['2026-10-16', '2026-10-18', '2026-10-19']],
    'yearly skips a paid year' => ['2026-10-15', 2, 'years', 16, 10, ['2027'], ['2026-10-16', '2028-10-16']],
    'yearly on today\'s date starts next year' => ['2026-10-16', 1, 'years', 16, 10, [], ['2027-10-16']],
    'yearly 29 February clamps and recovers' => ['2026-10-15', 2, 'years', 29, 2, [], ['2027-02-28', '2028-02-29']],
]);

test('a two-week period is a pair of ISO weeks counted from the anchor\'s week', function (string $date, string $expected) {
    // The anchor is Tuesday 29 December 2026, in the week of Monday 28 December.
    expect(ScheduleDateHelper::periodKey(Carbon::parse($date), 'two_weeks', Carbon::parse('2026-12-29')))->toBe($expected);
})->with([
    'the anchor itself' => ['2026-12-29', '0'],
    'the Monday of the anchor\'s week' => ['2026-12-28', '0'],
    'the Sunday that ends the anchor\'s pair, in 2027' => ['2027-01-10', '0'],
    'the Monday after the pair' => ['2027-01-11', '1'],
    'the Sunday before the anchor\'s week' => ['2026-12-27', '-1'],
    'the first week of the pair before' => ['2026-12-15', '-1'],
    'two pairs before' => ['2026-12-01', '-2'],
    'three pairs before' => ['2026-11-17', '-3'],
]);

test('two-week dates after today stay on the plan\'s alternate weeks and leave out blocked periods', function (string $today, int $count, int $weekday, array $blocked, array $expected) {
    $dates = ScheduleDateHelper::datesAfter(Carbon::parse($today), $count, 'two_weeks', $weekday, null, $blocked, Carbon::parse('2026-12-29'));

    expect(array_map(fn (Carbon $date) => $date->toDateString(), $dates))->toBe($expected);
})->with([
    'the next Tuesday is on the plan\'s week' => ['2026-12-14', 3, 2, [], ['2026-12-15', '2026-12-29', '2027-01-12']],
    'the next Tuesday is on the off week' => ['2026-12-16', 2, 2, [], ['2026-12-29', '2027-01-12']],
    'today on the plan\'s own Tuesday waits two weeks' => ['2026-12-15', 2, 2, [], ['2026-12-29', '2027-01-12']],
    'a paid period is skipped' => ['2026-11-20', 3, 2, ['-2'], ['2026-12-15', '2026-12-29', '2027-01-12']],
    'another weekday keeps the same weeks' => ['2026-11-20', 3, 1, [], ['2026-11-30', '2026-12-14', '2026-12-28']],
    'after the anchor' => ['2027-01-20', 2, 2, [], ['2027-01-26', '2027-02-09']],
]);

test('dates after today read the calendar date of the today they are given', function () {
    // 20:00 UTC on 15 October is already 10:00 on 16 October in Kiritimati (UTC+14).
    $today = Carbon::parse('2026-10-15 20:00', 'UTC')->setTimezone('Pacific/Kiritimati');

    expect(array_map(fn (Carbon $date) => $date->toDateString(), ScheduleDateHelper::datesAfter($today, 1, 'months', 16)))
        ->toBe(['2026-11-16']);
});

test('dates after today refuse a schedule without what it needs', function (string $periodType, ?int $day, ?int $month) {
    ScheduleDateHelper::datesAfter(Carbon::parse('2026-10-15'), 1, $periodType, $day, $month);
})->with([
    'weeks without a weekday' => ['weeks', null, null],
    'months without a day' => ['months', null, null],
    'years without a month' => ['years', 16, null],
    'two weeks without a weekday' => ['two_weeks', null, null],
    'two weeks without an anchor' => ['two_weeks', 2, null],
    'an unknown period type' => ['fortnights', 1, null],
])->throws(InvalidArgumentException::class);
