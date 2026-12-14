<?php

use App\Services\PickDateCalculationService;
use App\Services\SavingDayService;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * The pick-date step 3 calculation with a chosen saving day (#233). The clock is frozen on
 * Thursday 8 October 2026 at noon UTC, the goal is €1,200 and the target date is
 * 20 March 2027, the issue's own browser example.
 */
function pickDateWithSavingDay(array $savingDay = [], string $purchaseDate = '2027-03-20'): TestResponse
{
    return test()
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => null,
            ],
        ])
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', [
            'purchase_date' => $purchaseDate,
            ...$savingDay,
        ]);
}

/**
 * The response with the first and final saving dates removed, for comparing against the
 * service.
 */
function withoutFirstSavings(array $json): array
{
    foreach (['days', 'weeks', 'two_weeks', 'months', 'years'] as $period) {
        unset($json[$period]['first_saving'], $json[$period]['final_saving']);
    }

    return $json;
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('calculates exactly as before when no day is chosen, with every first saving tomorrow', function () {
    $json = pickDateWithSavingDay()->assertOk()->json();

    $unchanged = app(PickDateCalculationService::class)->calculateAllFrequencyOptions(Money::of(1200, 'EUR'), null, '2027-03-20');

    expect(withoutFirstSavings($json))->toEqual(json_decode(json_encode($unchanged), true))
        ->and($json['weeks']['frequency'])->toBe(24)
        ->and($json['months']['frequency'])->toBe(6);

    foreach (['days', 'weeks', 'months'] as $period) {
        expect($json[$period]['first_saving']['date'])->toBe('2026-10-09');
    }

    // 24 weeks and 6 months from 9 October
    expect($json['weeks']['final_saving']['date'])->toBe('2027-03-19')
        ->and($json['months']['final_saving']['date'])->toBe('2027-03-09');
});

it('ends the plan on its final saving, which can come well before the target date', function () {
    $json = pickDateWithSavingDay(['weekday' => 1, 'day_of_month' => 25])->assertOk()->json();

    // Twenty-three Mondays from 12 October, and five 25ths from 25 October, which ends
    // almost a month before the target
    expect($json['weeks']['final_saving'])->toBe(['date' => '2027-03-15', 'formatted' => 'Mon, Mar 15, 2027'])
        ->and($json['months']['final_saving']['date'])->toBe('2027-02-25');
});

it('keeps a chosen 31st on its anchor day for the final saving', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-15 12:00:00', 'UTC'));

    // 30 November, then 31 December, 31 January and 28 February fit before 20 March
    $json = pickDateWithSavingDay(['day_of_month' => 31])->assertOk()->json();

    expect($json['months']['first_saving']['date'])->toBe('2026-11-30')
        ->and($json['months']['final_saving']['date'])->toBe(
            Carbon::parse('2026-11-30')->startOfMonth()->addMonths($json['months']['frequency'] - 1)->endOfMonth()->toDateString()
        );
});

it('counts the monthly savings from the chosen day and changes only the monthly option', function () {
    $default = pickDateWithSavingDay()->json();
    $json = pickDateWithSavingDay(['day_of_month' => 25])->assertOk()->json();

    // 25 October, November, December, January and February fit before 20 March: five, not six.
    expect($json['months']['frequency'])->toBe(5)
        ->and($json['months']['amount']['amount']['amount'])->toBe('240.00')
        ->and($json['months']['first_saving'])->toBe(['date' => '2026-10-25', 'formatted' => 'Sun, Oct 25, 2026'])
        ->and($json['days'])->toEqual($default['days'])
        ->and($json['weeks'])->toEqual($default['weeks'])
        ->and($json['years'])->toEqual($default['years']);
});

it('counts the weekly savings from the chosen weekday and changes only the weekly option', function () {
    $default = pickDateWithSavingDay()->json();
    $json = pickDateWithSavingDay(['weekday' => 1])->assertOk()->json();

    // Mondays from 12 October to 15 March are 23 savings. 1,200 / 23 is 52.17, which rounds
    // up to 53, and 23 savings of 53 reach the goal (#643).
    $expected = app(PickDateCalculationService::class)->calculateAllFrequencyOptions(
        Money::of(1200, 'EUR'), null, '2027-03-20', Carbon::parse('2026-10-12')
    );

    expect($json['weeks']['first_saving']['date'])->toBe('2026-10-12')
        ->and($json['weeks']['frequency'])->toBe($expected['weeks']['frequency'])
        ->and($json['weeks']['amount']['amount']['amount'])->toBe('53.00')
        ->and($json['months'])->toEqual($default['months']);
});

it('starts the every-two-weeks option on the chosen weekday too', function () {
    $json = pickDateWithSavingDay(['weekday' => 1])->assertOk()->json();

    // Every second Monday from 12 October to 15 March is 12 savings of 100 (#1092).
    $expected = app(PickDateCalculationService::class)->calculateAllFrequencyOptions(
        Money::of(1200, 'EUR'), null, '2027-03-20', Carbon::parse('2026-10-12')
    );

    expect($json['two_weeks']['frequency'])->toBe(12)
        ->and($json['two_weeks']['frequency'])->toBe($expected['two_weeks']['frequency'])
        ->and($json['two_weeks']['amount']['amount']['amount'])->toBe('100.00');
});

it('leaves the every-two-weeks option alone when only a day of the month is chosen', function () {
    $default = pickDateWithSavingDay()->json();
    $json = pickDateWithSavingDay(['day_of_month' => 25])->assertOk()->json();

    expect($json['two_weeks'])->toEqual($default['two_weeks']);
});

it('counts the every-two-weeks savings of the mockup plan', function (?string $weeklyFirstSaving, int $count, string $amount) {
    // Goal 1,500, first saving Tuesday 17 November, target 31 December 2026 (#1092's canvas).
    $options = app(PickDateCalculationService::class)->calculateAllFrequencyOptions(
        Money::of(1500, 'EUR'),
        null,
        '2026-12-31',
        $weeklyFirstSaving ? Carbon::parse($weeklyFirstSaving) : null,
        null,
        null,
        Carbon::parse('2026-11-17')
    );

    expect($options['two_weeks']['frequency'])->toBe($count)
        ->and((string) $options['two_weeks']['amount']['amount']->getAmount())->toBe($amount)
        ->and(array_keys($options))->toBe(['days', 'weeks', 'two_weeks', 'months', 'years']);
})->with([
    'no weekday: 17 Nov, 1 Dec, 15 Dec, 29 Dec' => [null, 4, '375.00'],
    'Friday: 20 Nov, 4 Dec, 18 Dec' => ['2026-11-20', 3, '500.00'],
]);

it('writes the card dates with the month in letters in the page language', function () {
    app()->setLocale('tr');

    $json = test()
        ->withSession(['pick_date_step1' => ['price' => Money::of(1200, 'EUR'), 'starting_amount' => null]])
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/tr/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2027-03-20', 'day_of_month' => 25])
        ->assertOk()
        ->json();

    expect($json['months']['first_saving']['formatted'])->toContain('25 Eki 2026')
        ->and($json['months']['first_saving']['formatted'])->not->toContain('.10.');
});

it('stores the chosen day and the unchanged target date, but no first saving date', function () {
    pickDateWithSavingDay(['weekday' => 3, 'day_of_month' => 25])->assertOk();

    $step3 = session('pick_date_step3');

    expect($step3['date'])->toBe('2027-03-20')
        ->and($step3['weekday'])->toBe(3)
        ->and($step3['day_of_month'])->toBe(25);

    foreach (['days', 'weeks', 'months', 'years'] as $period) {
        expect($step3['calculations'][$period])->not->toHaveKey('first_saving')
            ->and($step3['calculations'][$period])->not->toHaveKey('final_saving');
    }
});

it('stores null for a day that was not chosen, so clearing a choice overrides the old one', function () {
    pickDateWithSavingDay(['day_of_month' => 25])->assertOk();
    pickDateWithSavingDay(['day_of_month' => ''])->assertOk();

    expect(session('pick_date_step3.day_of_month'))->toBeNull()
        ->and(session('pick_date_step3.calculations.months.frequency'))->toBe(6);
});

it('takes a guest\'s today from the browser timezone the page sends', function () {
    // 20:00 UTC on 8 October is already 9 October in Kiritimati, so the 9th means November.
    Carbon::setTestNow(Carbon::parse('2026-10-08 20:00:00', 'UTC'));

    $json = pickDateWithSavingDay(['day_of_month' => 9, 'timezone' => 'Pacific/Kiritimati'])->assertOk()->json();

    expect($json['months']['first_saving']['date'])->toBe('2026-11-09')
        ->and(session(SavingDayService::BROWSER_TIMEZONE_SESSION_KEY))->toBe('Pacific/Kiritimati');
});

it('returns no plan and no message when the chosen weekday first comes after the target date', function () {
    // The first Wednesday after Thursday 8 October is the 14th, a day after the target.
    $json = pickDateWithSavingDay(['weekday' => 3], '2026-10-13')->assertOk()->json();

    expect($json['weeks']['frequency'])->toBe(0)
        ->and($json['weeks']['amount'])->toBeNull()
        ->and($json['weeks'])->toHaveKey('message')
        ->and($json['weeks']['message'])->toBeNull()
        ->and($json['weeks'])->not->toHaveKey('first_saving');
});

it('refuses a saving day out of range', function (array $savingDay, string $field) {
    pickDateWithSavingDay($savingDay)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'weekday 0' => [['weekday' => 0], 'weekday'],
    'weekday 8' => [['weekday' => 8], 'weekday'],
    'day of month 32' => [['day_of_month' => 32], 'day_of_month'],
    'a non-number' => [['day_of_month' => 'last'], 'day_of_month'],
]);
