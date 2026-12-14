<?php

use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Enter-amount step 3 with a first saving date from step 1 (#887). The clock is frozen on
 * Thursday 8 October 2026 at noon UTC; €1,200 at €100 a saving is 12 savings, starting on
 * Monday 1 March 2027.
 */
function enterAmountFromFirstSavingDate(?string $startDate, array $savingDay = []): TestResponse
{
    return test()
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => Money::of(0, 'EUR'),
                'start_date' => $startDate,
            ],
        ])
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => 100,
            ...$savingDay,
        ]);
}

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('starts every card on the first saving date and counts the target dates from it', function () {
    $json = enterAmountFromFirstSavingDate('2027-03-01')->assertOk()->json();

    expect(collect($json['first_savings'])->pluck('date')->unique()->all())->toBe(['2027-03-01'])
        ->and($json['options']['days']['target_date_raw'])->toBe('2027-03-12')
        ->and($json['options']['weeks']['target_date_raw'])->toBe('2027-05-17')
        ->and($json['options']['months']['target_date_raw'])->toBe('2028-02-01')
        ->and($json['options']['years']['target_date_raw'])->toBe('2038-03-01');
});

it('puts a chosen day on the first occurrence on or after the first saving date', function () {
    $json = enterAmountFromFirstSavingDate('2027-03-01', ['weekday' => 5, 'day_of_month' => 1])->assertOk()->json();

    // Friday 5 March, and 1 March itself
    expect($json['first_savings']['weeks']['date'])->toBe('2027-03-05')
        ->and($json['first_savings']['months']['date'])->toBe('2027-03-01')
        ->and($json['options']['weeks']['target_date_raw'])->toBe('2027-05-21');
});

it('starts today when the first saving date has passed', function () {
    // A draft saved with 5 October and resumed on 8 October starts on the day it was resumed (#962)
    $json = enterAmountFromFirstSavingDate('2026-10-05')->assertOk()->json();

    expect(collect($json['first_savings'])->pluck('date')->unique()->all())->toBe(['2026-10-08']);
});
