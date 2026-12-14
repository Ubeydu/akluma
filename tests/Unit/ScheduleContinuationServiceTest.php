<?php

namespace Tests\Unit;

use App\Services\ScheduleContinuationService;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * @param  array<int, string>  $pendingDates
 * @return array{0: int|null, 1: int|null}
 */
function continuationSavingDay(array $pendingDates, string $periodType): array
{
    return (new ScheduleContinuationService)->savingDay(
        array_map(fn (string $date) => Carbon::parse($date), $pendingDates),
        $periodType
    );
}

test('the saver\'s day comes from the latest pending saving', function (array $pendingDates, string $periodType, array $expected) {
    expect(continuationSavingDay($pendingDates, $periodType))->toBe($expected);
})->with([
    'A: the 16th' => [['2026-12-16', '2027-01-16', '2027-02-16', '2027-03-16'], 'months', [16, null]],
    'B: changed from the 25th to the 16th on 20 October' => [['2026-10-25', '2026-11-16', '2026-12-16', '2027-03-16'], 'months', [16, null]],
    'B in any order' => [['2027-03-16', '2026-10-25', '2026-12-16', '2026-11-16'], 'months', [16, null]],
    'C: the 31st ending in March' => [['2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31'], 'months', [31, null]],
    'D: the 31st ending in April' => [['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], 'months', [31, null]],
    'E: the 30th ending in April' => [['2027-01-30', '2027-02-28', '2027-03-30', '2027-04-30'], 'months', [30, null]],
    'F: the 31st ending in February' => [['2026-12-31', '2027-01-31', '2027-02-28'], 'months', [31, null]],
    'G: the 28th ending in February' => [['2027-01-28', '2027-02-28'], 'months', [28, null]],
    'H: one saving on 30 November' => [['2026-11-30'], 'months', [30, null]],
    'two short month ends with a paid month between' => [['2027-04-30', '2027-06-30'], 'months', [30, null]],
    'an older smaller day is passed over' => [['2026-10-25', '2027-01-31', '2027-02-28'], 'months', [31, null]],
    'I: Mondays' => [['2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23'], 'weeks', [1, null]],
    'every second Tuesday' => [['2026-11-17', '2026-12-01', '2026-12-15'], 'two_weeks', [2, null]],
    'every second week, changed from Tuesday to Monday' => [['2026-11-17', '2026-11-30', '2026-12-14'], 'two_weeks', [1, null]],
    'J: 16 October yearly' => [['2026-10-16', '2028-10-16'], 'years', [16, 10]],
    'a 29 February yearly plan in a common year' => [['2028-02-29', '2029-02-28'], 'years', [29, 2]],
    'K: daily' => [['2026-10-16', '2026-10-17'], 'days', [null, null]],
    'daily with nothing pending' => [[], 'days', [null, null]],
]);

test('a weekly, monthly or yearly plan with nothing pending has no saving day', function (string $periodType) {
    continuationSavingDay([], $periodType);
})->with(['weeks', 'two_weeks', 'months', 'years'])->throws(InvalidArgumentException::class);
