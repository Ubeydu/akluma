<?php

use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Pick-date step 3 with a first saving date from step 1 (#887). The clock is frozen on
 * Thursday 8 October 2026 at noon UTC, the goal is €1,200 and the first saving date is
 * Monday 1 March 2027.
 */
function pickDateFromFirstSavingDate(?string $startDate, string $purchaseDate, array $savingDay = []): TestResponse
{
    return test()
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => null,
                'start_date' => $startDate,
            ],
        ])
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', [
            'purchase_date' => $purchaseDate,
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

it('starts every card on the first saving date and counts from it', function () {
    $json = pickDateFromFirstSavingDate('2027-03-01', '2027-06-01')->assertOk()->json();

    foreach (['days', 'weeks', 'months'] as $period) {
        expect($json[$period]['first_saving']['date'])->toBe('2027-03-01');
    }

    // 1 March to 1 June: 93 days, 14 weeks (1 March to 31 May) and 4 months
    expect($json['days']['frequency'])->toBe(93)
        ->and($json['weeks']['frequency'])->toBe(14)
        ->and($json['months']['frequency'])->toBe(4)
        ->and($json['weeks']['final_saving']['date'])->toBe('2027-05-31')
        ->and($json['months']['final_saving']['date'])->toBe('2027-06-01');
});

it('puts a chosen day on the first occurrence on or after the first saving date', function () {
    // Friday and the 15th, after Monday 1 March
    $json = pickDateFromFirstSavingDate('2027-03-01', '2027-06-30', ['weekday' => 5, 'day_of_month' => 15])
        ->assertOk()->json();

    expect($json['weeks']['first_saving']['date'])->toBe('2027-03-05')
        ->and($json['months']['first_saving']['date'])->toBe('2027-03-15');
});

it('refuses a target before the first saving date with a message naming it', function () {
    pickDateFromFirstSavingDate('2027-03-01', '2027-01-15')
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'purchase_date' => "Your target date can't be before your first saving date (Mon, Mar 1, 2027).",
        ]);
});

it('accepts a target on the first saving date itself', function () {
    pickDateFromFirstSavingDate('2027-03-01', '2027-03-01')->assertOk();
});

it('starts today when the first saving date has passed', function () {
    // A draft saved with 5 October and resumed on 8 October starts on the day it was resumed (#962)
    $json = pickDateFromFirstSavingDate('2026-10-05', '2027-03-20')->assertOk()->json();

    expect($json['days']['first_saving']['date'])->toBe('2026-10-08');
});

it('sets the target date input minimum to the first saving date', function () {
    $this->actingAs(User::factory()->create(['timezone' => 'UTC']))
        ->withSession([
            'chosen_strategy' => 'pick-date',
            'pick_date_step1' => [
                'name' => 'Trip',
                'currency' => 'EUR',
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => null,
                'start_date' => '2027-03-01',
            ],
        ])
        ->get('/en/create-piggy-bank/pick-date/step-3')
        ->assertOk()
        ->assertSee('min="2027-03-01"', false);
});

it('marks the target date as a date field with a calendar icon on touch screens', function () {
    $session = [
        'chosen_strategy' => 'pick-date',
        'pick_date_step1' => [
            'name' => 'Trip',
            'currency' => 'EUR',
            'price' => Money::of(1200, 'EUR'),
            'starting_amount' => null,
        ],
    ];

    $this->withSession($session)
        ->get('/en/create-piggy-bank/pick-date/step-3')
        ->assertOk()
        ->assertSeeInOrder(['id="saving_date"', 'data-date-input-icon', 'id="dateError"'], false);

    $this->actingAs(User::factory()->create())
        ->withSession($session)
        ->get('/en/create-piggy-bank/pick-date/step-3')
        ->assertOk()
        ->assertSeeInOrder(['id="saving_date"', 'data-date-input-icon', 'id="dateError"'], false);
});

it('labels the target date input as the date to reach the saving goal', function () {
    $this->actingAs(User::factory()->create())
        ->withSession([
            'chosen_strategy' => 'pick-date',
            'pick_date_step1' => [
                'name' => 'Trip',
                'currency' => 'EUR',
                'price' => Money::of(1200, 'EUR'),
                'starting_amount' => null,
            ],
        ])
        ->get('/en/create-piggy-bank/pick-date/step-3')
        ->assertOk()
        ->assertSee('Date you want to reach your saving goal');
});
