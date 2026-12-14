<?php

use App\Models\User;
use App\Models\UserIncome;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * The enter-saving-amount step-3 endpoint quotes the user a completion date per frequency.
 * It must agree with the schedule SavingScheduleService actually generates, or the summary
 * page compares the real final payment against a date that was never reachable.
 *
 * The date tests put their user on Europe/Istanbul, which is on the test clock's UTC date at
 * every frozen time here, because a schedule starts on the saver's tomorrow (#750) and the
 * factory's timezone is random.
 *
 * @return array<string, mixed>
 */
function targetDatesFor(User $user, int $priceWhole, int $savingAmountWhole): array
{
    return actingAs($user)
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of($priceWhole, 'EUR'),
                'starting_amount' => Money::of(0, 'EUR'),
            ],
        ])
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => $savingAmountWhole,
        ])
        ->json('options');
}

it('quotes a month-end completion date that a real schedule can actually reach', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-01-30'); // schedules start 2026-01-31
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

    // 600 / 100 = 6 periods, so the last one is 5 months after 31 January.
    $options = targetDatesFor($user, 600, 100);

    // target_date is written by a second, duplicated expression, so it is pinned separately:
    // reverting only that line would otherwise leave the whole suite green.
    expect($options['months']['periods'])->toEqual(6)
        ->and($options['months']['target_date_raw'])->toBe('2026-06-30')
        ->and($options['months']['target_date'])->toBe('Tue, Jun 30, 2026');
});

it('quotes a leap-day yearly completion date without overflowing into March', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2028-02-28'); // schedules start 2028-02-29
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

    $options = targetDatesFor($user, 400, 100);

    expect($options['years']['periods'])->toEqual(4)
        ->and($options['years']['target_date_raw'])->toBe('2031-02-28')
        ->and($options['years']['target_date'])->toBe('Fri, Feb 28, 2031');
});

it('leaves daily and weekly quotes on a fixed interval', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-01-30');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

    $options = targetDatesFor($user, 400, 100);

    expect($options['days']['target_date_raw'])->toBe('2026-02-03')
        ->and($options['days']['target_date'])->toBe('Tue, Feb 3, 2026')
        ->and($options['weeks']['target_date_raw'])->toBe('2026-02-21')
        ->and($options['weeks']['target_date'])->toBe('Sat, Feb 21, 2026')
        ->and($options['two_weeks']['target_date_raw'])->toBe('2026-03-14')
        ->and($options['two_weeks']['target_date'])->toBe('Sat, Mar 14, 2026');
});

it('leaves a safe-day monthly quote unchanged', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-01-14'); // schedules start 2026-01-15
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

    $options = targetDatesFor($user, 400, 100);

    expect($options['months']['target_date_raw'])->toBe('2026-04-15')
        ->and($options['months']['target_date'])->toBe('Wed, Apr 15, 2026');
});

// ──────────────────────────────────────────────────
// Income share (#76): beside options, never inside it
// ──────────────────────────────────────────────────

/**
 * The whole response, for the income-share cases; targetDatesFor() returns only options.
 */
function targetDatesResponseFor(?User $user, int $savingAmountWhole = 100): TestResponse
{
    $test = $user ? actingAs($user) : test();

    return $test
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of(600, 'EUR'),
                'starting_amount' => Money::of(0, 'EUR'),
            ],
        ])
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => $savingAmountWhole,
        ]);
}

it('sends one share per income period beside the options, null where no row matches', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    $json = targetDatesResponseFor($user)->assertOk()->json();

    // 100 a month against 4,000 a month.
    expect($json['income_shares'])->toBe([
        'weeks' => null,
        'months' => ['label' => 'Share of your monthly income', 'value' => '3%'],
        'years' => null,
    ]);
});

it('keeps every entry under options free of any income share', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    $options = targetDatesResponseFor($user)->assertOk()->json('options');

    foreach (['days', 'weeks', 'months', 'years'] as $period) {
        expect($options[$period])->not->toHaveKey('income_share')
            ->and($options[$period])->not->toHaveKey('income_shares');
    }

    expect(json_encode($options))->not->toContain('income_share');
});

it('names the periods with no row in the missing-income hint, and omits it when all match', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 4000]);

    $hint = targetDatesResponseFor($user)->assertOk()->json('income_share_missing');

    expect($hint)->toContain('enter your weekly and yearly income in EUR')
        ->and($hint)->toContain('href="'.localizedRoute('localized.profile.edit').'"');

    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'weeks', 'amount' => 1000]);
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'years', 'amount' => 48000]);
    $user->unsetRelation('incomes');

    expect(targetDatesResponseFor($user)->assertOk()->json())->not->toHaveKey('income_share_missing');
});

it('sends neither the shares nor the hint to a guest', function () {
    app()->setLocale('en');

    $json = targetDatesResponseFor(null)->assertOk()->json();

    expect($json)->toHaveKeys(['success', 'options'])
        ->and($json)->not->toHaveKey('income_shares')
        ->and($json)->not->toHaveKey('income_share_missing');
});

// ──────────────────────────────────────────────────
// Target, extra and last saving per option (#612, #1079)
// ──────────────────────────────────────────────────

/**
 * The split is computed once, so every option totals the same and carries the same last
 * saving. The target is the price minus the starting amount, which is why these cases use a
 * non-zero starting amount: a zero one would hide a target that ignored it.
 *
 * @return array<string, mixed>
 */
function overshootOptionsFor(int $priceWhole, int $startingWhole, int $savingAmountWhole): array
{
    return test()
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of($priceWhole, 'USD'),
                'starting_amount' => Money::of($startingWhole, 'USD'),
            ],
        ])
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => $savingAmountWhole,
        ])
        ->assertOk()
        ->json('options');
}

it('ends every option on a smaller last saving instead of overshooting', function () {
    app()->setLocale('en');

    // 10,000 minus 1,500 leaves 8,500; four savings of 1,750 are 7,000, so the fifth is 1,500.
    $options = overshootOptionsFor(10000, 1500, 1750);

    foreach (['days', 'weeks', 'months', 'years'] as $period) {
        expect($options[$period]['periods'])->toEqual(5)
            ->and($options[$period]['saving_amount']['formatted_value'])->toBe('$1,750.00')
            ->and($options[$period]['last_saving_amount']['amount'])->toBe(['amount' => '1500.00', 'currency' => 'USD'])
            ->and($options[$period]['last_saving_amount']['formatted_value'])->toBe('$1,500.00')
            ->and($options[$period]['total_amount']['formatted_value'])->toBe('$8,500.00')
            ->and($options[$period]['target_amount']['amount'])->toBe(['amount' => '8500.00', 'currency' => 'USD'])
            ->and($options[$period]['target_amount']['formatted_value'])->toBe('$8,500.00')
            ->and($options[$period]['extra_savings']['amount'])->toBe(['amount' => '0.00', 'currency' => 'USD']);
    }
});

it('folds a last saving under a quarter of the amount into the one before it', function () {
    app()->setLocale('en');

    // Four savings of 2,050 are 8,200, leaving 300, under a quarter of 2,050: the fourth is 2,350.
    $options = overshootOptionsFor(10000, 1500, 2050);

    foreach (['days', 'weeks', 'months', 'years'] as $period) {
        expect($options[$period]['periods'])->toEqual(4)
            ->and($options[$period]['last_saving_amount']['formatted_value'])->toBe('$2,350.00')
            ->and($options[$period]['total_amount']['formatted_value'])->toBe('$8,500.00')
            ->and($options[$period]['extra_savings']['amount'])->toBe(['amount' => '0.00', 'currency' => 'USD']);
    }
});

it('sends no last saving and a zero overshoot when the saving amount divides the target exactly', function () {
    app()->setLocale('en');

    // 10,000 minus 1,500 leaves 8,500, which 1,700 divides five times exactly.
    $options = overshootOptionsFor(10000, 1500, 1700);

    foreach (['days', 'weeks', 'months', 'years'] as $period) {
        expect($options[$period]['periods'])->toEqual(5)
            ->and($options[$period])->not->toHaveKey('last_saving_amount')
            ->and($options[$period]['target_amount']['formatted_value'])->toBe('$8,500.00')
            ->and($options[$period]['extra_savings']['amount'])->toBe(['amount' => '0.00', 'currency' => 'USD'])
            ->and($options[$period]['extra_savings']['formatted_value'])->toBe('$0.00');
    }
});

it('refuses cents for a zero-decimal currency instead of throwing', function (string $cents, bool $accepted) {
    app()->setLocale('en');
    $user = User::factory()->create();

    $response = actingAs($user)
        ->withSession([
            'pick_date_step1' => [
                'currency' => 'JPY',
                'price' => Money::of(100000, 'JPY'),
                'starting_amount' => Money::of(0, 'JPY'),
            ],
        ])
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => 5000,
            'saving_amount_cents' => $cents,
        ]);

    $accepted
        ? $response->assertOk()->assertJson(['success' => true])
        : $response->assertUnprocessable()->assertJsonValidationErrors(['saving_amount_cents']);
})->with([
    'the 00 the page sends' => ['00', true],
    'nonzero cents' => ['50', false],
]);

// ──────────────────────────────────────────────────
// Exact period count with cents (#829)
// ──────────────────────────────────────────────────

/**
 * In floating point, 199.9 / 19.99 lands a hair above 10, so a float ceil() counted an
 * eleventh saving. Each pair here divides exactly and miscounted that way.
 *
 * @return array<string, mixed>
 */
function centsOptionsFor(string $target, string $savingWhole, string $savingCents): array
{
    return test()
        ->withSession([
            'pick_date_step1' => [
                'price' => Money::of($target, 'EUR'),
                'starting_amount' => Money::of(0, 'EUR'),
            ],
        ])
        ->postJson('/en/create-piggy-bank/enter-saving-amount/calculate-target-dates', [
            'saving_amount_whole' => $savingWhole,
            'saving_amount_cents' => $savingCents,
        ])
        ->assertOk()
        ->json('options');
}

it('counts exactly when a saving with cents divides the target', function (string $target, string $whole, string $cents, int $periods) {
    app()->setLocale('en');

    $options = centsOptionsFor($target, $whole, $cents);

    foreach (['days', 'weeks', 'months', 'years'] as $period) {
        expect($options[$period]['periods'])->toEqual($periods)
            ->and($options[$period]['extra_savings']['amount'])->toBe(['amount' => '0.00', 'currency' => 'EUR'])
            ->and($options[$period]['total_amount']['amount'])->toBe(['amount' => $target, 'currency' => 'EUR']);
    }
})->with([
    '199.90 / 19.99' => ['199.90', '19', '99', 10],
    '116.65 / 23.33' => ['116.65', '23', '33', 5],
    '131.30 / 10.10' => ['131.30', '10', '10', 13],
    '139.93 / 19.99' => ['139.93', '19', '99', 7],
]);

it('puts the last daily saving on the tenth day for 199.90 / 19.99', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17'); // schedules start 2026-10-18
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

    actingAs($user);
    $options = centsOptionsFor('199.90', '19', '99');

    expect($options['days']['target_date_raw'])->toBe('2026-10-27');
});

it('folds a cents leftover into the last saving instead of adding an eleventh', function () {
    app()->setLocale('en');

    // 200.00 / 19.99 is 10.005: ten savings leave 0.10, which joins the tenth.
    $options = centsOptionsFor('200.00', '19', '99');

    expect($options['days']['periods'])->toEqual(10)
        ->and($options['days']['last_saving_amount']['amount'])->toBe(['amount' => '20.09', 'currency' => 'EUR'])
        ->and($options['days']['total_amount']['amount'])->toBe(['amount' => '200.00', 'currency' => 'EUR'])
        ->and($options['days']['extra_savings']['amount'])->toBe(['amount' => '0.00', 'currency' => 'EUR']);
});
