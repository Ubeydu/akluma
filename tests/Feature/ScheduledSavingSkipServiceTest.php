<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduledSavingSkipService;
use Carbon\Carbon;

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A scheduled piggy bank with one saving per due date, all pending unless stated.
 *
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<int, string>  $dates  Due dates, numbered 1..n in this order
 * @return array{0: PiggyBank, 1: array<int, ScheduledSaving>} Savings keyed by saving number
 */
function skipServicePiggyBank(array $dates, string $amount = '250.00', array $attributes = [], string $timezone = 'UTC'): array
{
    $user = User::factory()->create(['timezone' => $timezone]);

    $piggyBank = PiggyBank::factory()->create(array_merge([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => 'active',
        'currency' => 'EUR',
        // Before every test's "today", so no saving is dated the creation day (#1033)
        'created_at' => '2026-07-01 12:00:00',
    ], $attributes));

    $savings = [];
    foreach ($dates as $offset => $date) {
        $savings[$offset + 1] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => $amount,
            'archived' => false,
        ]);
    }

    return [$piggyBank, $savings];
}

/**
 * @param  array<int, ScheduledSaving>  $savings
 * @return array<int, string> Fresh amounts keyed by saving number
 */
function skipServiceAmounts(array $savings): array
{
    return collect($savings)->map(fn (ScheduledSaving $saving) => (string) $saving->fresh()->amount)->all();
}

const SKIP_SERVICE_MONTHLY = ['2026-08-23', '2026-10-23', '2026-11-23', '2026-12-23', '2027-01-23', '2027-02-23'];

it('spreads a saving due today over the not-yet-due savings in whole units, earliest first', function () {
    [$piggyBank, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY);
    $savings[1]->update(['status' => 'saved']);
    Carbon::setTestNow('2026-11-23 12:00:00');

    $pendingTotalBefore = $piggyBank->scheduledSavings()->where('status', 'pending')->sum('amount');
    $balanceBefore = $piggyBank->balance;
    $remainingBefore = $piggyBank->remaining_amount;

    app(ScheduledSavingSkipService::class)->skip($savings[3]);

    expect(skipServiceAmounts($savings))->toBe([
        1 => '250.00',
        2 => '250.00',
        3 => '250.00',
        4 => '334.00',
        5 => '333.00',
        6 => '333.00',
    ])
        ->and($savings[3]->fresh()->status)->toBe('skipped')
        ->and($piggyBank->scheduledSavings()->where('status', 'pending')->sum('amount'))->toEqual($pendingTotalBefore)
        ->and($piggyBank->fresh()->balance)->toEqual($balanceBefore)
        ->and($piggyBank->fresh()->remaining_amount)->toEqual($remainingBefore)
        ->and(PiggyBankTransaction::where('piggy_bank_id', $piggyBank->id)->count())->toBe(0);
});

it('skips an overdue saving without growing another overdue saving', function () {
    [, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY);
    Carbon::setTestNow('2026-11-30 12:00:00');

    app(ScheduledSavingSkipService::class)->skip($savings[2]);

    expect(skipServiceAmounts($savings))->toBe([
        1 => '250.00',
        2 => '250.00',
        3 => '250.00',
        4 => '334.00',
        5 => '333.00',
        6 => '333.00',
    ]);
});

it('gives leftover units one each to the earliest savings when a small amount spreads over many', function () {
    $dates = collect(range(0, 29))->map(fn (int $day) => Carbon::parse('2026-11-01')->addDays($day)->toDateString())->all();
    [, $savings] = skipServicePiggyBank($dates, '10.00', ['selected_frequency' => 'days']);
    Carbon::setTestNow('2026-11-01 12:00:00');

    app(ScheduledSavingSkipService::class)->skip($savings[1]);

    $amounts = skipServiceAmounts($savings);

    expect(array_slice($amounts, 1, 10))->each->toBe('11.00')
        ->and(array_slice($amounts, 11, 19))->each->toBe('10.00');
});

it('puts the cents of a typed amount on the final saving only', function () {
    [, $savings] = skipServicePiggyBank(['2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23', '2026-11-30'], '12.50', ['selected_frequency' => 'weeks']);
    Carbon::setTestNow('2026-11-02 12:00:00');

    app(ScheduledSavingSkipService::class)->skip($savings[1]);

    expect(skipServiceAmounts($savings))->toBe([
        1 => '12.50',
        2 => '15.50',
        3 => '15.50',
        4 => '15.50',
        5 => '16.00',
    ]);
});

it('splits a zero-decimal currency in whole units', function () {
    [, $savings] = skipServicePiggyBank(['2026-11-23', '2026-12-23', '2027-01-23', '2027-02-23'], '1000.00', ['currency' => 'XOF']);
    Carbon::setTestNow('2026-11-23 12:00:00');

    app(ScheduledSavingSkipService::class)->skip($savings[1]);

    expect(skipServiceAmounts($savings))->toBe([
        1 => '1000.00',
        2 => '1334.00',
        3 => '1333.00',
        4 => '1333.00',
    ]);
});

it('refuses a saving that is not due yet and changes nothing', function () {
    [, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY);
    Carbon::setTestNow('2026-11-23 12:00:00');

    expect(fn () => app(ScheduledSavingSkipService::class)->skip($savings[4]))
        ->toThrow(InvalidArgumentException::class);

    expect($savings[4]->fresh()->status)->toBe('pending')
        ->and(skipServiceAmounts($savings))->each->toBe('250.00');
});

it('refuses when nothing is left that is not due yet', function () {
    [, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY);
    Carbon::setTestNow('2027-03-01 12:00:00');

    expect(fn () => app(ScheduledSavingSkipService::class)->skip($savings[5]))
        ->toThrow(InvalidArgumentException::class);

    expect($savings[5]->fresh()->status)->toBe('pending');
});

it('refuses the final saving on its own due date', function () {
    [, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY);
    Carbon::setTestNow('2027-02-23 12:00:00');

    expect(fn () => app(ScheduledSavingSkipService::class)->skip($savings[6]))
        ->toThrow(InvalidArgumentException::class);
});

it('refuses a piggy bank that is not active', function (string $status) {
    [, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY, attributes: ['status' => $status]);
    Carbon::setTestNow('2026-11-23 12:00:00');

    expect(fn () => app(ScheduledSavingSkipService::class)->skip($savings[3]))
        ->toThrow(InvalidArgumentException::class);

    expect($savings[3]->fresh()->status)->toBe('pending');
})->with(['paused', 'done', 'cancelled']);

it('refuses a saving that is not pending or is archived', function (array $change) {
    [, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY);
    $savings[3]->update($change);
    Carbon::setTestNow('2026-11-23 12:00:00');

    expect(fn () => app(ScheduledSavingSkipService::class)->skip($savings[3]))
        ->toThrow(InvalidArgumentException::class);

    expect(skipServiceAmounts($savings)[4])->toBe('250.00');
})->with([
    'saved' => [['status' => 'saved']],
    'skipped' => [['status' => 'skipped']],
    'archived' => [['archived' => true]],
]);

it('decides "today" in the user\'s timezone', function () {
    // 22:30 UTC on 22 November is already 23 November in Istanbul (UTC+3)
    Carbon::setTestNow(Carbon::parse('2026-11-22 22:30:00', 'UTC'));

    [, $istanbulSavings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY, timezone: 'Europe/Istanbul');
    app(ScheduledSavingSkipService::class)->skip($istanbulSavings[3]);

    [, $utcSavings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY, timezone: 'UTC');

    expect($istanbulSavings[3]->fresh()->status)->toBe('skipped')
        ->and(fn () => app(ScheduledSavingSkipService::class)->skip($utcSavings[3]))
        ->toThrow(InvalidArgumentException::class);
});

it('answers isDue and notYetDueCount without changing anything', function () {
    [$piggyBank, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY);
    $service = app(ScheduledSavingSkipService::class);

    expect($service->isDue($savings[3], '2026-11-23'))->toBeTrue()
        ->and($service->isDue($savings[4], '2026-11-23'))->toBeFalse()
        ->and($service->notYetDueCount($piggyBank, '2026-11-23'))->toBe(3)
        ->and($service->notYetDueCount($piggyBank, '2027-02-23'))->toBe(0);
});

it('computes the shares the dialog shows and the skip applies', function (string $amount, int $count, array $expected) {
    expect(app(ScheduledSavingSkipService::class)->spreadShares($amount, $count))->toBe($expected);
})->with([
    'EUR 250 over 3' => ['250.00', 3, [8400, 8300, 8300]],
    'EUR 250 over 4' => ['250.00', 4, [6300, 6300, 6200, 6200]],
    'typed 12.50 over 4' => ['12.50', 4, [300, 300, 300, 350]],
    'even split' => ['300.00', 3, [10000, 10000, 10000]],
    'one saving' => ['250.00', 1, [25000]],
]);

it('spreads any amount over the not-yet-due savings through the one method a skip uses', function () {
    [$piggyBank, $savings] = skipServicePiggyBank(SKIP_SERVICE_MONTHLY);
    $service = app(ScheduledSavingSkipService::class);

    $absorbing = $service->spreadOverNotYetDue($piggyBank, '12.50', '2026-11-23');

    expect($absorbing->pluck('saving_number')->all())->toBe([4, 5, 6])
        ->and(skipServiceAmounts($savings))->toBe([
            1 => '250.00',
            2 => '250.00',
            3 => '250.00',
            4 => '254.00',
            5 => '254.00',
            6 => '254.50',
        ])
        ->and(fn () => $service->spreadOverNotYetDue($piggyBank, '10.00', '2027-02-23'))
        ->toThrow(InvalidArgumentException::class);
});
