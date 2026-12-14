<?php

namespace Tests\Unit;

use App\Services\SavingScheduleService;
use Brick\Money\Money;
use Carbon\Carbon;
use Tests\TestCase;

uses(TestCase::class);

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * generateSchedule() anchors on Carbon::tomorrow() and ignores its $targetDate argument
 * entirely, so the argument here is arbitrary. That parameter must stay dead: the three
 * callers pass three incompatible things (a Y-m-d string, a locale-formatted date, and an
 * end date), so honouring it would break two of them.
 *
 * @return array<int, string>
 */
function scheduleDatesFor(int $frequency, string $periodType): array
{
    $schedule = app(SavingScheduleService::class)->generateSchedule(
        '2099-01-01',
        $frequency,
        $periodType,
        ['amount' => Money::of('100.00', 'EUR')]
    );

    return array_column($schedule, 'date');
}

// ──────────────────────────────────────────────────
// Month-end anchors
// ──────────────────────────────────────────────────

test('a monthly schedule anchored on the 31st clamps short months and recovers', function () {
    Carbon::setTestNow('2026-01-30'); // tomorrow is 2026-01-31

    expect(scheduleDatesFor(6, 'months'))->toBe([
        '2026-01-31',
        '2026-02-28',
        '2026-03-31',
        '2026-04-30',
        '2026-05-31',
        '2026-06-30',
    ]);
});

test('a monthly schedule anchored on the 30th clamps only February', function () {
    Carbon::setTestNow('2026-01-29'); // tomorrow is 2026-01-30

    expect(scheduleDatesFor(4, 'months'))->toBe([
        '2026-01-30',
        '2026-02-28',
        '2026-03-30',
        '2026-04-30',
    ]);
});

test('a monthly schedule anchored on the 29th survives a leap February', function () {
    Carbon::setTestNow('2028-01-28'); // tomorrow is 2028-01-29, and 2028 is a leap year

    expect(scheduleDatesFor(3, 'months'))->toBe([
        '2028-01-29',
        '2028-02-29',
        '2028-03-29',
    ]);
});

test('a yearly schedule anchored on a leap day clamps instead of overflowing into March', function () {
    Carbon::setTestNow('2028-02-28'); // tomorrow is 2028-02-29

    expect(scheduleDatesFor(4, 'years'))->toBe([
        '2028-02-29',
        '2029-02-28',
        '2030-02-28',
        '2031-02-28',
    ]);
});

// ──────────────────────────────────────────────────
// Non-regression: everything that already worked
// ──────────────────────────────────────────────────

test('a monthly schedule on a safe day is unchanged', function () {
    Carbon::setTestNow('2026-01-14'); // tomorrow is 2026-01-15

    expect(scheduleDatesFor(4, 'months'))->toBe([
        '2026-01-15',
        '2026-02-15',
        '2026-03-15',
        '2026-04-15',
    ]);
});

test('daily and weekly schedules keep a fixed interval', function (string $periodType, array $expected) {
    Carbon::setTestNow('2026-01-30');

    expect(scheduleDatesFor(3, $periodType))->toBe($expected);
})->with([
    'days' => ['days', ['2026-01-31', '2026-02-01', '2026-02-02']],
    'weeks' => ['weeks', ['2026-01-31', '2026-02-07', '2026-02-14']],
]);

test('payment numbers and amounts are untouched by the date arithmetic', function () {
    Carbon::setTestNow('2026-01-30');

    $schedule = app(SavingScheduleService::class)->generateSchedule(
        '2099-01-01',
        3,
        'months',
        ['amount' => Money::of('100.00', 'EUR')]
    );

    expect(array_column($schedule, 'payment_number'))->toBe([1, 2, 3])
        ->and(array_map(fn ($row) => (string) $row['amount']->getAmount(), $schedule))
        ->toBe(['100.00', '100.00', '100.00'])
        ->and($schedule[0])->toHaveKeys(['payment_number', 'date', 'formatted_date', 'amount']);
});

test('an unknown period type is still rejected', function () {
    Carbon::setTestNow('2026-01-30');

    expect(fn () => scheduleDatesFor(3, 'fortnights'))
        ->toThrow(\InvalidArgumentException::class);
});
