<?php

use App\Models\PiggyBank;
use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * A schedule with no chosen saving day starts on the saver's own tomorrow, not the server's
 * UTC tomorrow (#750). Each clock is an explicit UTC instant where the saver's date differs
 * from UTC's and from Istanbul's, the test suite's zone, so only the saver's date passes:
 * 17:00 UTC on 17 October is 07:00 on the 18th in Kiritimati (UTC+14), and 10:00 UTC on
 * 17 October is 23:00 on the 16th in Pago Pago (UTC-11).
 */
function saversTomorrowStep1(string $strategy = 'enter-saving-amount'): array
{
    return [
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'Saver\'s tomorrow',
            'currency' => 'EUR',
            'price' => Money::of(1200, 'EUR'),
            'starting_amount' => null,
            'link' => null,
            'details' => null,
            'preview' => [],
        ],
    ];
}

/**
 * Enter-amount step 3 at €100 a saving (12 savings), then the submit the page's form makes.
 * Returns the step 3 JSON.
 */
function saversTomorrowEnterAmountStep3(string $frequency, array $extra = []): array
{
    $json = test()
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => 100,
            ...$extra,
        ])
        ->assertOk()
        ->json();

    test()->post('/en/create-piggy-bank/enter-saving-amount/process-step-3', [
        'selected_frequency' => $frequency,
        'saving_amount' => '100.00',
        'target_dates' => json_encode($json['options']),
        'weekday' => '',
        'day_of_month' => '',
    ])->assertSessionHasNoErrors();

    return $json;
}

/**
 * Pick-date step 3 for a 20 March 2027 target, then the frequency choice. Returns the step 3
 * JSON.
 */
function saversTomorrowPickDateStep3(string $frequency, array $extra = []): array
{
    $json = test()
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', [
            'purchase_date' => '2027-03-20',
            ...$extra,
        ])
        ->assertOk()
        ->json();

    test()->postJson('/create-piggy-bank/pick-date/store-frequency', ['frequency_type' => $frequency])->assertOk();

    return $json;
}

beforeEach(function () {
    app()->setLocale('en');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('starts a signed-in saver east of UTC on their own tomorrow, from step 3 to the created schedule', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-17 17:00:00', 'UTC'));
    actingAs(User::factory()->create(['timezone' => 'Pacific/Kiritimati']))->withSession(saversTomorrowStep1());

    $step3 = saversTomorrowEnterAmountStep3('days');

    expect(collect($step3['first_savings'])->pluck('date')->unique()->all())->toBe(['2026-10-19'])
        ->and($step3['options']['days']['target_date_raw'])->toBe('2026-10-30');

    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/enter-saving-amount/store')->assertRedirect();

    $dates = PiggyBank::latest('id')->first()->scheduledSavings()->orderBy('saving_number')->pluck('saving_date')
        ->map(fn ($date) => Carbon::parse($date)->toDateString());

    expect($dates->first())->toBe('2026-10-19')
        ->and($dates->last())->toBe('2026-10-30');
});

it('starts a guest west of UTC on their own tomorrow, on step 3 and on the summary', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-17 10:00:00', 'UTC'));
    $this->withSession(saversTomorrowStep1());

    $step3 = saversTomorrowEnterAmountStep3('months', ['timezone' => 'Pacific/Pago_Pago']);
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();
    $schedule = collect(session('payment_schedule'));

    expect($step3['first_savings']['months']['date'])->toBe('2026-10-17')
        ->and($step3['options']['months']['target_date_raw'])->toBe('2027-09-17')
        ->and($schedule->first()['date'])->toBe('2026-10-17')
        ->and($schedule->last()['date'])->toBe('2027-09-17');
});

it('starts a guest whose browser sent no timezone on the UTC tomorrow', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-17 17:00:00', 'UTC'));
    $this->withSession(saversTomorrowStep1());

    $step3 = saversTomorrowEnterAmountStep3('days');
    $this->get('/en/create-piggy-bank/enter-saving-amount/show-summary')->assertOk();

    expect($step3['first_savings']['days']['date'])->toBe('2026-10-18')
        ->and(session('payment_schedule')[0]['date'])->toBe('2026-10-18');
});

it('counts a signed-in pick-date saver east of UTC from their own tomorrow, through to the created schedule', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-17 17:00:00', 'UTC'));
    actingAs(User::factory()->create(['timezone' => 'Pacific/Kiritimati']))->withSession(saversTomorrowStep1('pick-date'));

    $step3 = saversTomorrowPickDateStep3('days');

    // €1,200 rounds to 150 daily savings of €8 either way, so the dates tell the starts apart:
    // 150 days from the 19th end on 17 March, from the UTC tomorrow, the 18th, on the 16th.
    expect($step3['days']['frequency'])->toBe(150)
        ->and($step3['days']['first_saving']['date'])->toBe('2026-10-19')
        ->and($step3['days']['final_saving']['date'])->toBe('2027-03-17')
        ->and($step3['weeks']['first_saving']['date'])->toBe('2026-10-19')
        ->and($step3['months']['first_saving']['date'])->toBe('2026-10-19');

    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $this->post('/en/create-piggy-bank/pick-date/store')->assertRedirect();

    $dates = PiggyBank::latest('id')->first()->scheduledSavings()->orderBy('saving_number')->pluck('saving_date')
        ->map(fn ($date) => Carbon::parse($date)->toDateString());

    expect($dates->first())->toBe('2026-10-19')
        ->and($dates->last())->toBe('2027-03-17');
});

it('counts a pick-date guest west of UTC from their own tomorrow, on step 3 and on the summary', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-17 10:00:00', 'UTC'));
    $this->withSession(saversTomorrowStep1('pick-date'));

    $step3 = saversTomorrowPickDateStep3('weeks', ['timezone' => 'Pacific/Pago_Pago']);
    $this->get('/en/create-piggy-bank/pick-date/show-summary')->assertOk();
    $schedule = collect(session('payment_schedule'));

    expect($step3['weeks']['first_saving']['date'])->toBe('2026-10-17')
        ->and($schedule->first()['date'])->toBe('2026-10-17')
        ->and($schedule)->toHaveCount($step3['weeks']['frequency'])
        ->and($schedule->last()['date'])->toBe($step3['weeks']['final_saving']['date']);
});

it('refuses a pick-date target on the saver\'s own today east of UTC, though the UTC date is a day behind', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-17 17:00:00', 'UTC'));
    actingAs(User::factory()->create(['timezone' => 'Pacific/Kiritimati']))->withSession(saversTomorrowStep1('pick-date'));

    $this->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2026-10-18'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('purchase_date');

    $this->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', ['purchase_date' => '2026-10-19'])
        ->assertOk();
});

it('accepts a pick-date target on a guest\'s own tomorrow west of UTC, though it is already the UTC date', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-17 10:00:00', 'UTC'));
    $this->withSession(saversTomorrowStep1('pick-date'));

    $json = $this->postJson('/en/create-piggy-bank/pick-date/calculate-frequencies', [
        'purchase_date' => '2026-10-17',
        'timezone' => 'Pacific/Pago_Pago',
    ])->assertOk()->json();

    expect($json)->not->toHaveKey('error')
        ->and($json)->not->toHaveKey('success');
});

it('sets the earliest target date from the signed-in saver\'s timezone and leaves a guest\'s to the browser', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-17 17:00:00', 'UTC'));

    actingAs(User::factory()->create(['timezone' => 'Pacific/Kiritimati']))
        ->withSession(saversTomorrowStep1('pick-date'))
        ->get('/en/create-piggy-bank/pick-date/step-3')
        ->assertOk()
        ->assertSee('min="2026-10-19"', false)
        ->assertDontSee('data-browser-min', false);

    auth()->logout();

    $this->withSession(saversTomorrowStep1('pick-date'))
        ->get('/en/create-piggy-bank/pick-date/step-3')
        ->assertOk()
        ->assertSee('data-browser-min', false);
});
