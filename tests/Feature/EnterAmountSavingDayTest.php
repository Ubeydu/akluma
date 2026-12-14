<?php

use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * The enter-saving-amount step 3 calculation and submit with a chosen saving day (#233).
 * The clock is frozen on Thursday 8 October 2026 at noon UTC; €1,200 at €100 a saving is
 * 12 savings, the issue's own browser example.
 */
function enterAmountWithSavingDay(array $savingDay = []): TestResponse
{
    return test()
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => Money::of(0, 'EUR'),
            ],
        ])
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => 100,
            ...$savingDay,
        ]);
}

function postEnterAmountStep3WithSavingDay(array $savingDay): TestResponse
{
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    return actingAs($user)
        ->withSession([
            'chosen_strategy' => 'enter-saving-amount',
            'pick_date_step1' => [
                'name' => 'Saving day',
                'currency' => 'EUR',
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => Money::of(0, 'EUR'),
                'preview' => [],
            ],
        ])
        ->from('/en/create-piggy-bank/enter-saving-amount/step-3')
        ->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
            'selected_frequency' => 'months',
            'saving_amount' => '100.00',
            'target_dates' => '{}',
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

it('quotes the same target dates as before when no day is chosen, with every first saving tomorrow', function () {
    $json = enterAmountWithSavingDay()->assertOk()->json();

    expect($json['options']['weeks']['target_date_raw'])->toBe('2026-12-25')
        ->and($json['options']['two_weeks']['target_date_raw'])->toBe('2027-03-12')
        ->and(array_keys($json['options']))->toBe(['days', 'weeks', 'two_weeks', 'months', 'years'])
        ->and($json['options']['months']['target_date_raw'])->toBe('2027-09-09')
        ->and(collect($json['first_savings'])->pluck('date')->unique()->all())->toBe(['2026-10-09']);
});

it('moves the monthly first saving and target date to the chosen day and keeps the amount and count', function () {
    $default = enterAmountWithSavingDay()->json();
    $json = enterAmountWithSavingDay(['day_of_month' => 3])->assertOk()->json();

    $months = $json['options']['months'];

    expect($json['first_savings']['months'])->toBe(['date' => '2026-11-03', 'formatted' => 'Tue, Nov 3, 2026'])
        ->and($months['target_date_raw'])->toBe('2027-10-03')
        ->and($months['target_date'])->toBe('Sun, Oct 3, 2027')
        ->and($months['periods'])->toEqual(12)
        ->and($months['total_amount'])->toEqual($default['options']['months']['total_amount'])
        ->and($json['options']['days'])->toEqual($default['options']['days'])
        ->and($json['options']['weeks'])->toEqual($default['options']['weeks'])
        ->and($json['options']['years'])->toEqual($default['options']['years']);
});

it('moves the weekly first saving and target date to the chosen weekday only', function () {
    $default = enterAmountWithSavingDay()->json();
    $json = enterAmountWithSavingDay(['weekday' => 1])->assertOk()->json();

    // Twelve Mondays from 12 October end on 28 December.
    expect($json['first_savings']['weeks']['date'])->toBe('2026-10-12')
        ->and($json['options']['weeks']['target_date_raw'])->toBe('2026-12-28')
        ->and($json['options']['months'])->toEqual($default['options']['months'])
        ->and($json['first_savings']['months']['date'])->toBe('2026-10-09');
});

it('moves the every-two-weeks first saving and target date to the chosen weekday too', function () {
    $default = enterAmountWithSavingDay()->json();
    $json = enterAmountWithSavingDay(['weekday' => 1])->assertOk()->json();

    // Twelve savings on every second Monday from 12 October end on 15 March (#1092).
    expect($json['first_savings']['two_weeks'])->toBe(['date' => '2026-10-12', 'formatted' => 'Mon, Oct 12, 2026'])
        ->and($json['options']['two_weeks']['target_date_raw'])->toBe('2027-03-15')
        ->and($json['options']['two_weeks']['target_date'])->toBe('Mon, Mar 15, 2027')
        ->and($json['options']['two_weeks']['periods'])->toEqual(12)
        ->and($json['options']['two_weeks']['total_amount'])->toEqual($default['options']['two_weeks']['total_amount']);
});

it('leaves the every-two-weeks option alone when only a day of the month is chosen', function () {
    $default = enterAmountWithSavingDay()->json();
    $json = enterAmountWithSavingDay(['day_of_month' => 3])->assertOk()->json();

    expect($json['options']['two_weeks'])->toEqual($default['options']['two_weeks'])
        ->and($json['first_savings']['two_weeks'])->toEqual($default['first_savings']['two_weeks']);
});

it('carries a chosen 31st through short months to the right target date', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-15 12:00:00', 'UTC'));

    $json = enterAmountWithSavingDay(['day_of_month' => 31])->assertOk()->json();

    // First saving 30 November, then the 31st again: the twelfth is 31 October 2027, not the 30th.
    expect($json['first_savings']['months']['date'])->toBe('2026-11-30')
        ->and($json['options']['months']['target_date_raw'])->toBe('2027-10-31');
});

it('keeps the first saving dates out of the options that round-trip into drafts', function () {
    $json = enterAmountWithSavingDay(['weekday' => 1, 'day_of_month' => 3])->json();

    foreach (['days', 'weeks', 'months', 'years'] as $period) {
        expect($json['options'][$period])->not->toHaveKey('first_saving');
    }
});

it('takes a guest\'s today from the browser timezone the page sends', function () {
    // 20:00 UTC on 8 October is already 9 October in Kiritimati, so the 9th means November.
    Carbon::setTestNow(Carbon::parse('2026-10-08 20:00:00', 'UTC'));

    $json = enterAmountWithSavingDay(['day_of_month' => 9, 'timezone' => 'Pacific/Kiritimati'])->assertOk()->json();

    expect($json['first_savings']['months']['date'])->toBe('2026-11-09');
});

it('refuses a saving day out of range on the calculation', function () {
    enterAmountWithSavingDay(['weekday' => 9])->assertUnprocessable()->assertJsonValidationErrors('weekday');
});

it('stores the chosen day with the step 3 data on submit', function () {
    postEnterAmountStep3WithSavingDay(['weekday' => '2', 'day_of_month' => '25'])->assertSessionHasNoErrors();

    expect(session('enter_saving_amount_step3.weekday'))->toBe(2)
        ->and(session('enter_saving_amount_step3.day_of_month'))->toBe(25);
});

it('stores null on submit when no day was chosen', function () {
    postEnterAmountStep3WithSavingDay(['weekday' => '', 'day_of_month' => ''])->assertSessionHasNoErrors();

    expect(session('enter_saving_amount_step3.weekday'))->toBeNull()
        ->and(session('enter_saving_amount_step3.day_of_month'))->toBeNull();
});

it('refuses a saving day out of range on submit', function () {
    postEnterAmountStep3WithSavingDay(['day_of_month' => '32'])
        ->assertRedirect('/en/create-piggy-bank/enter-saving-amount/step-3')
        ->assertSessionHasErrors('day_of_month');
});
