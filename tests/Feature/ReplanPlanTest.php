<?php

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Enums\ReplanMode;
use App\Enums\ReplanOutcome;
use App\Exceptions\StalePlanException;
use App\Helpers\CurrencyHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ReplanPlan;
use App\Services\ScheduleForecastService;
use App\Services\ScheduleRecalculationService;
use Carbon\Carbon;

/**
 * What "Change Your Plan" decides (#573): ScheduleRecalculationService::plan() is the only
 * place a new schedule is worked out, and it writes nothing.
 *
 * Unless a test says otherwise the clock is frozen on Friday 13 November 2026 at noon UTC
 * and the saver is on UTC. The plan of the mockups is "New laptop": euros, monthly on the
 * 7th, goal 3,000, five savings of 250 saved from 7 July to 7 November 2026, and seven of
 * 250 pending from 7 December 2026 to 7 June 2027.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-11-13 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A scheduled piggy bank with the given savings, numbered in the order given. A saved
 * saving also gets its ledger row, so the balance is real.
 *
 * @param  array<int, array{0: string, 1: int|float, 2?: string}>  $savings  Date, amount and status (pending when left out)
 * @param  array<string, mixed>  $attributes
 */
function replanPiggyBank(array $savings, float $goal, string $frequency = 'months', array $attributes = []): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create(array_merge([
        'user_id' => User::factory()->create(['timezone' => 'UTC'])->id,
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'EUR',
        'selected_frequency' => $frequency,
        'starting_amount' => 0,
        'final_total' => $goal,
    ], $attributes));

    foreach (array_values($savings) as $offset => $saving) {
        $status = $saving[2] ?? ScheduledSaving::STATUS_PENDING;

        $row = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'amount' => $saving[1],
            'saving_date' => $saving[0],
            'status' => $status,
            'saved_amount' => $status === ScheduledSaving::STATUS_SAVED ? $saving[1] : null,
        ]);

        if ($status === ScheduledSaving::STATUS_SAVED) {
            $piggyBank->transactions()->create([
                'user_id' => $piggyBank->user_id,
                'scheduled_saving_id' => $row->id,
                'type' => 'scheduled_add',
                'amount' => $saving[1],
            ]);
        }
    }

    return $piggyBank;
}

/**
 * The plan of the mockups: 3,000 in euros, 1,250 saved, seven monthly savings of 250 left.
 */
function replanLaptop(): PiggyBank
{
    return replanPiggyBank([
        ['2026-07-07', 250, 'saved'], ['2026-08-07', 250, 'saved'], ['2026-09-07', 250, 'saved'],
        ['2026-10-07', 250, 'saved'], ['2026-11-07', 250, 'saved'],
        ['2026-12-07', 250], ['2027-01-07', 250], ['2027-02-07', 250], ['2027-03-07', 250],
        ['2027-04-07', 250], ['2027-05-07', 250], ['2027-06-07', 250],
    ], 3000);
}

function replanAddMoney(PiggyBank $piggyBank, float $amount): void
{
    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => $amount,
    ]);
}

function replanPlan(PiggyBank $piggyBank, ReplanMode $mode, string $value): ReplanPlan
{
    return app(ScheduleRecalculationService::class)->plan($piggyBank->fresh(), $mode, $value);
}

/**
 * @return array<int, array{0: string, 1: string}> Date and amount of each new saving
 */
function replanRows(ReplanPlan $plan): array
{
    return array_map(fn (array $row) => [$row['saving_date'], $row['amount']], $plan->rows);
}

/**
 * @return array<int, int>
 */
function replanPendingIds(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()->where('status', 'pending')->active()
        ->orderBy('saving_date')->orderBy('saving_number')->pluck('id')->all();
}

it('splits what is left at a new amount and ends on a smaller last saving', function () {
    $piggyBank = replanLaptop();

    $plan = replanPlan($piggyBank, ReplanMode::Amount, '400');

    expect($plan->outcome)->toBe(ReplanOutcome::Replanned)
        ->and(replanRows($plan))->toBe([
            ['2026-12-07', '400.00'], ['2027-01-07', '400.00'], ['2027-02-07', '400.00'], ['2027-03-07', '400.00'],
            ['2027-04-07', '150.00'],
        ])
        ->and(array_column($plan->rows, 'saving_number'))->toBe([13, 14, 15, 16, 17])
        ->and(array_column($plan->rows, 'skip_reminder'))->toBe([false, false, false, false, false])
        ->and($plan->archivedIds)->toBe(replanPendingIds($piggyBank))
        ->and((string) $plan->oldGoal->getAmount())->toBe('3000.00')
        ->and((string) $plan->newGoal->getAmount())->toBe('3000.00')
        ->and($plan->changesGoal())->toBeFalse()
        ->and((string) $plan->balance->getAmount())->toBe('1250.00')
        ->and((string) $plan->oldUsualAmount->getAmount())->toBe('250.00')
        ->and((string) $plan->newUsualAmount->getAmount())->toBe('400.00')
        ->and($plan->oldLastDate->toDateString())->toBe('2027-06-07')
        ->and($plan->newLastDate->toDateString())->toBe('2027-04-07')
        ->and($plan->pendingCount)->toBe(7)
        ->and($plan->savedCount)->toBe(5)
        ->and($plan->overdueCount)->toBe(0)
        ->and($plan->wasUneven)->toBeFalse();
});

it('remakes the plan for a new goal at the usual amount and folds a small leftover into the last saving', function () {
    $plan = replanPlan(replanLaptop(), ReplanMode::Goal, '2800');

    expect($plan->outcome)->toBe(ReplanOutcome::Replanned)
        ->and(replanRows($plan))->toBe([
            ['2026-12-07', '250.00'], ['2027-01-07', '250.00'], ['2027-02-07', '250.00'], ['2027-03-07', '250.00'],
            ['2027-04-07', '250.00'], ['2027-05-07', '300.00'],
        ])
        ->and((string) $plan->newGoal->getAmount())->toBe('2800.00')
        ->and($plan->changesGoal())->toBeTrue()
        ->and((string) $plan->newUsualAmount->getAmount())->toBe('250.00')
        ->and($plan->newLastDate->toDateString())->toBe('2027-05-07');
});

it('adds savings at the end for a raised goal', function () {
    $plan = replanPlan(replanLaptop(), ReplanMode::Goal, '3500');

    expect($plan->outcome)->toBe(ReplanOutcome::Replanned)
        ->and($plan->rows)->toHaveCount(9)
        ->and(array_unique(array_column($plan->rows, 'amount')))->toBe(['250.00'])
        ->and($plan->newLastDate->toDateString())->toBe('2027-08-07');
});

it('never folds a leftover when that would leave a single saving', function () {
    $piggyBank = replanPiggyBank([['2026-12-07', 525], ['2027-01-07', 525]], 1050);

    expect(replanRows(replanPlan($piggyBank, ReplanMode::Amount, '1000')))
        ->toBe([['2026-12-07', '1000.00'], ['2027-01-07', '50.00']]);
});

it('makes one saving of exactly what is left for an amount at or above it', function (string $amount) {
    $plan = replanPlan(replanLaptop(), ReplanMode::Amount, $amount);

    expect($plan->outcome)->toBe(ReplanOutcome::Replanned)
        ->and(replanRows($plan))->toBe([['2026-12-07', '1750.00']])
        ->and($plan->newLastDate->toDateString())->toBe('2026-12-07');
})->with(['above what is left' => '5000', 'exactly what is left' => '1750']);

it('completes the piggy bank for a goal at or below what is saved', function (string $goal) {
    $plan = replanPlan(replanLaptop(), ReplanMode::Goal, $goal);

    expect($plan->outcome)->toBe(ReplanOutcome::Completes)
        ->and($plan->rows)->toBe([])
        ->and($plan->archivedIds)->toBe([])
        ->and($plan->split)->toBeNull()
        ->and($plan->newUsualAmount)->toBeNull()
        ->and($plan->newLastDate)->toBeNull()
        ->and($plan->pendingCount)->toBe(7)
        ->and((string) $plan->newGoal->getAmount())->toBe(number_format((float) $goal, 2, '.', ''));
})->with(['below what is saved' => '1200', 'exactly what is saved' => '1250']);

it('calls a plan unchanged when the goal and every pending saving would stay', function (ReplanMode $mode, string $value) {
    $plan = replanPlan(replanLaptop(), $mode, $value);

    expect($plan->outcome)->toBe(ReplanOutcome::Unchanged)
        ->and($plan->rows)->toHaveCount(7);
})->with([
    'the amount the plan already has' => [ReplanMode::Amount, '250'],
    'the goal the plan already has' => [ReplanMode::Goal, '3000.00'],
]);

it('remakes an uneven plan at the usual amount when the goal changes', function () {
    // "Lower my savings" (#1105) left 8 savings of 583 and 4 of 584 after 5,000 of extra money
    $savings = [];
    foreach (range(0, 11) as $offset) {
        $savings[] = [Carbon::parse('2026-11-26')->addMonthsNoOverflow($offset)->toDateString(), $offset < 8 ? 583 : 584];
    }
    $piggyBank = replanPiggyBank($savings, 12000);
    replanAddMoney($piggyBank, 5000);

    $plan = replanPlan($piggyBank, ReplanMode::Goal, '13000');

    expect($plan->wasUneven)->toBeTrue()
        ->and((string) $plan->oldUsualAmount->getAmount())->toBe('583.00')
        ->and($plan->rows)->toHaveCount(14)
        ->and(array_count_values(array_column($plan->rows, 'amount')))->toBe(['583.00' => 13, '421.00' => 1])
        ->and($plan->rows[13]['amount'])->toBe('421.00');
});

it('does not call a plan uneven when only its last saving differs', function () {
    $piggyBank = replanPiggyBank([
        ['2026-12-07', 150], ['2027-01-07', 150], ['2027-02-07', 150], ['2027-03-07', 100],
    ], 550);

    expect(replanPlan($piggyBank, ReplanMode::Goal, '700')->wasUneven)->toBeFalse()
        ->and(replanPlan($piggyBank, ReplanMode::Amount, '200')->wasUneven)->toBeFalse();
});

it('still calls the same goal a change on an uneven plan, because the savings are evened out', function () {
    $piggyBank = replanPiggyBank([['2026-12-07', 300], ['2027-01-07', 300], ['2027-02-07', 200], ['2027-03-07', 200]], 1000);

    $plan = replanPlan($piggyBank, ReplanMode::Goal, '1000');

    // The tie between 300 and 200 goes to the earliest saving
    expect($plan->outcome)->toBe(ReplanOutcome::Replanned)
        ->and((string) $plan->oldUsualAmount->getAmount())->toBe('300.00')
        ->and(replanRows($plan))->toBe([
            ['2026-12-07', '300.00'], ['2027-01-07', '300.00'], ['2027-02-07', '300.00'], ['2027-03-07', '100.00'],
        ]);
});

it('remakes a plan whose only pending saving is a smaller last one at the amount chosen last', function () {
    $piggyBank = replanPiggyBank([
        ['2026-07-07', 400, 'saved'], ['2026-08-07', 400, 'saved'], ['2026-09-07', 400, 'saved'], ['2026-10-07', 400, 'saved'],
        ['2026-12-07', 150],
    ], 1750);

    $plan = replanPlan($piggyBank, ReplanMode::Goal, '2550');

    expect((string) $plan->oldUsualAmount->getAmount())->toBe('400.00')
        ->and(replanRows($plan))->toBe([['2026-12-07', '400.00'], ['2027-01-07', '400.00'], ['2027-02-07', '150.00']]);
});

it('makes overdue savings part of the new plan, which starts after today', function (ReplanMode $mode, string $value) {
    $piggyBank = replanPiggyBank([
        ['2026-10-07', 250], ['2026-11-07', 250], ['2026-12-07', 250], ['2027-01-07', 250],
    ], 1000);

    $plan = replanPlan($piggyBank, $mode, $value);

    expect($plan->overdueCount)->toBe(2)
        ->and($plan->rows[0]['saving_date'])->toBe('2026-12-07')
        ->and(collect($plan->rows)->every(fn (array $row) => $row['saving_date'] > '2026-11-13'))->toBeTrue()
        ->and($plan->archivedIds)->toHaveCount(4);
})->with([
    'a goal change' => [ReplanMode::Goal, '1200'],
    'an amount change' => [ReplanMode::Amount, '500'],
]);

it('dates the new savings on the saver\'s day in every frequency', function (string $frequency, array $pendingDates, array $expectedDates) {
    $piggyBank = replanPiggyBank(array_map(fn (string $date) => [$date, 100], $pendingDates), 100 * count($pendingDates), $frequency);

    $plan = replanPlan($piggyBank, ReplanMode::Amount, '150');

    expect(array_column($plan->rows, 'saving_date'))->toBe($expectedDates)
        ->and(array_column($plan->rows, 'amount'))->toBe(['150.00', '150.00']);
})->with([
    'daily' => ['days', ['2026-11-14', '2026-11-15', '2026-11-16'], ['2026-11-14', '2026-11-15']],
    // 17 November 2026 is a Tuesday
    'weekly' => ['weeks', ['2026-11-17', '2026-11-24', '2026-12-01'], ['2026-11-17', '2026-11-24']],
    'every two weeks' => ['two_weeks', ['2026-11-17', '2026-12-01', '2026-12-15'], ['2026-11-17', '2026-12-01']],
    'monthly' => ['months', ['2026-12-07', '2027-01-07', '2027-02-07'], ['2026-12-07', '2027-01-07']],
    'yearly' => ['years', ['2027-06-07', '2028-06-07', '2029-06-07'], ['2027-06-07', '2028-06-07']],
]);

it('plans whole amounts for a currency without decimals', function () {
    $piggyBank = replanPiggyBank([
        ['2026-12-07', 50000], ['2027-01-07', 50000], ['2027-02-07', 50000],
        ['2027-03-07', 50000], ['2027-04-07', 50000], ['2027-05-07', 50000],
    ], 300000, 'months', ['currency' => 'JPY']);

    $amountPlan = replanPlan($piggyBank, ReplanMode::Amount, '70000');
    $goalPlan = replanPlan($piggyBank, ReplanMode::Goal, '310000');

    expect(array_column($amountPlan->rows, 'amount'))->toBe(['70000', '70000', '70000', '70000', '20000'])
        ->and((string) $goalPlan->oldUsualAmount->getAmount())->toBe('50000')
        ->and(array_column($goalPlan->rows, 'amount'))->toBe(['50000', '50000', '50000', '50000', '50000', '60000']);
});

it('keeps today without a reminder on a plan\'s first day', function () {
    $piggyBank = replanPiggyBank([['2026-11-13', 100], ['2026-12-13', 100], ['2027-01-13', 100]], 300);
    $piggyBank->scheduledSavings()->where('saving_number', 1)->update(['skip_reminder' => true]);

    $plan = replanPlan($piggyBank, ReplanMode::Amount, '150');

    expect(replanRows($plan))->toBe([['2026-11-13', '150.00'], ['2026-12-13', '150.00']])
        ->and(array_column($plan->rows, 'skip_reminder'))->toBe([true, false]);
});

it('refuses a piggy bank that is not an active scheduled one', function (array $attributes) {
    $piggyBank = replanLaptop();
    $piggyBank->update($attributes);

    expect(fn () => replanPlan($piggyBank, ReplanMode::Amount, '400'))
        ->toThrow(InvalidArgumentException::class, __('piggy_bank_not_active'));
})->with([
    'paused' => [['status' => 'paused']],
    'done' => [['status' => 'done']],
    'cancelled' => [['status' => 'cancelled']],
    'classic' => [['type' => 'classic']],
]);

it('refuses a value that is not positive', function (ReplanMode $mode) {
    expect(fn () => replanPlan(replanLaptop(), $mode, '0'))
        ->toThrow(InvalidArgumentException::class, __('New periodic amount must be greater than 0'));
})->with([ReplanMode::Amount, ReplanMode::Goal]);

it('refuses a plan that needs dates when no saving is pending', function (ReplanMode $mode, string $value) {
    $piggyBank = replanPiggyBank([['2026-10-07', 250, 'saved'], ['2026-11-07', 250, 'saved']], 1000);

    expect(fn () => replanPlan($piggyBank, $mode, $value))
        ->toThrow(InvalidArgumentException::class, __('No pending scheduled savings to recalculate'));
})->with([
    'an amount change' => [ReplanMode::Amount, '100'],
    'a goal above what is saved' => [ReplanMode::Goal, '2000'],
]);

it('still completes a piggy bank with no pending saving for a goal at or below what is saved', function () {
    $piggyBank = replanPiggyBank([['2026-10-07', 250, 'saved'], ['2026-11-07', 250, 'saved']], 1000);

    expect(replanPlan($piggyBank, ReplanMode::Goal, '500')->outcome)->toBe(ReplanOutcome::Completes);
});

it('writes nothing', function () {
    $piggyBank = replanLaptop();
    $before = [
        $piggyBank->scheduledSavings()->orderBy('id')->get()->toArray(),
        $piggyBank->fresh()->getAttributes(),
        $piggyBank->events()->count(),
    ];

    replanPlan($piggyBank, ReplanMode::Amount, '400');
    replanPlan($piggyBank, ReplanMode::Goal, '2800');
    replanPlan($piggyBank, ReplanMode::Goal, '1200');

    expect([
        $piggyBank->scheduledSavings()->orderBy('id')->get()->toArray(),
        $piggyBank->fresh()->getAttributes(),
        $piggyBank->events()->count(),
    ])->toBe($before);
});

it('gives the same fingerprint for the same plan and another for another value or mode', function () {
    $piggyBank = replanLaptop();

    $fingerprint = replanPlan($piggyBank, ReplanMode::Amount, '400')->fingerprint();

    expect($fingerprint)->toMatch('/^[0-9a-f]{64}$/')
        ->and(replanPlan($piggyBank, ReplanMode::Amount, '400.00')->fingerprint())->toBe($fingerprint)
        ->and(replanPlan($piggyBank, ReplanMode::Amount, '401')->fingerprint())->not->toBe($fingerprint)
        ->and(replanPlan($piggyBank, ReplanMode::Goal, '400')->fingerprint())->not->toBe($fingerprint);
});

it('changes the fingerprint when a saving is marked as saved', function () {
    $piggyBank = replanLaptop();
    $fingerprint = replanPlan($piggyBank, ReplanMode::Amount, '400')->fingerprint();

    $saving = $piggyBank->scheduledSavings()->where('saving_number', 6)->firstOrFail();
    $saving->update(['status' => 'saved', 'saved_amount' => 250]);
    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id, 'scheduled_saving_id' => $saving->id, 'type' => 'scheduled_add', 'amount' => 250,
    ]);

    expect(replanPlan($piggyBank, ReplanMode::Amount, '400')->fingerprint())->not->toBe($fingerprint);
});

it('changes the fingerprint when money is added', function () {
    $piggyBank = replanLaptop();
    $fingerprint = replanPlan($piggyBank, ReplanMode::Amount, '400')->fingerprint();

    replanAddMoney($piggyBank, 10);

    expect(replanPlan($piggyBank, ReplanMode::Amount, '400')->fingerprint())->not->toBe($fingerprint);
});

it('changes the fingerprint when the saver\'s midnight passes', function () {
    $piggyBank = replanPiggyBank([['2026-11-14', 100], ['2026-11-15', 100], ['2026-11-16', 100]], 300, 'days');
    $plan = replanPlan($piggyBank, ReplanMode::Amount, '150');

    Carbon::setTestNow('2026-11-14 00:00:01');
    $later = replanPlan($piggyBank, ReplanMode::Amount, '150');

    expect($plan->rows[0]['saving_date'])->toBe('2026-11-14')
        ->and($later->rows[0]['saving_date'])->toBe('2026-11-15')
        ->and($later->fingerprint())->not->toBe($plan->fingerprint());
});

it('changes the fingerprint of a plan that completes when money is added', function () {
    $piggyBank = replanLaptop();
    $plan = replanPlan($piggyBank, ReplanMode::Goal, '1200');

    replanAddMoney($piggyBank, 10);
    $later = replanPlan($piggyBank, ReplanMode::Goal, '1200');

    expect($later->outcome)->toBe(ReplanOutcome::Completes)
        ->and($later->rows)->toBe([])
        ->and($later->fingerprint())->not->toBe($plan->fingerprint());
});

/*
|--------------------------------------------------------------------------
| apply(): the write stores exactly what plan() decided
|--------------------------------------------------------------------------
*/

function replanApply(PiggyBank $piggyBank, ReplanMode $mode, string $value, ?string $fingerprint = null): ReplanPlan
{
    $fingerprint ??= replanPlan($piggyBank, $mode, $value)->fingerprint();

    return app(ScheduleRecalculationService::class)->apply($piggyBank->fresh(), $mode, $value, $fingerprint);
}

/**
 * The pending, non-archived savings as the plan's rows are written, in due-date order.
 *
 * @return array<int, array{saving_number: int, amount: string, saving_date: string, skip_reminder: bool}>
 */
function replanStoredRows(PiggyBank $piggyBank): array
{
    $decimals = CurrencyHelper::decimalPlaces($piggyBank->currency);

    return $piggyBank->scheduledSavings()->where('status', 'pending')->active()
        ->orderBy('saving_date')->orderBy('saving_number')->get()
        ->map(fn (ScheduledSaving $saving) => [
            'saving_number' => $saving->saving_number,
            'amount' => number_format((float) $saving->amount, $decimals, '.', ''),
            'saving_date' => $saving->saving_date->toDateString(),
            'skip_reminder' => $saving->skip_reminder,
        ])->all();
}

/**
 * Everything a refused write must leave alone.
 *
 * @return array<int, mixed>
 */
function replanSnapshot(PiggyBank $piggyBank): array
{
    return [
        $piggyBank->scheduledSavings()->orderBy('id')->get()->toArray(),
        $piggyBank->fresh()->getAttributes(),
        $piggyBank->events()->count(),
    ];
}

it('stores the plan row for row', function (string $frequency, array $pendingDates, string $currency, int $each, ReplanMode $mode, string $value) {
    $piggyBank = replanPiggyBank(
        array_map(fn (string $date) => [$date, $each], $pendingDates),
        $each * count($pendingDates),
        $frequency,
        ['currency' => $currency],
    );
    $oldIds = replanPendingIds($piggyBank);

    $plan = replanPlan($piggyBank, $mode, $value);
    $written = replanApply($piggyBank, $mode, $value, $plan->fingerprint());
    $piggyBank = $piggyBank->fresh();

    expect($written->fingerprint())->toBe($plan->fingerprint())
        ->and($plan->outcome)->toBe(ReplanOutcome::Replanned)
        ->and($plan->archivedIds)->toBe($oldIds)
        ->and(replanStoredRows($piggyBank))->toBe($plan->rows)
        ->and(ScheduledSaving::whereKey($oldIds)->where('archived', true)->count())->toBe(count($oldIds))
        ->and($piggyBank->scheduledSavings()->where('status', 'pending')->active()->pluck('recalculation_version')->unique()->all())->toBe([2])
        ->and((float) $piggyBank->getRawOriginal('final_total'))->toBe((float) ($each * count($pendingDates)))
        ->and($piggyBank->current_goal)->toBe($plan->newGoal->getAmount()->toFloat())
        ->and($piggyBank->uptodate_final_total === null)->toBe($mode === ReplanMode::Amount)
        ->and(round((float) $piggyBank->scheduledSavings()->where('status', 'pending')->active()->sum('amount'), 2))->toBe($piggyBank->remaining_amount)
        ->and(app(ScheduleForecastService::class)->forecast($piggyBank)['state'])->toBe(ScheduleForecastService::ON_TRACK)
        ->and($piggyBank->finalSaving()->saving_number)->toBe(collect($plan->rows)->last()['saving_number'])
        ->and($piggyBank->finalSaving()->saving_date->toDateString())->toBe($plan->newLastDate->toDateString());
})->with(function () {
    $plans = [
        'daily' => ['days', ['2026-11-14', '2026-11-15', '2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19'], 'EUR', 100],
        'weekly' => ['weeks', ['2026-11-17', '2026-11-24', '2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'], 'EUR', 100],
        'every two weeks' => ['two_weeks', ['2026-11-17', '2026-12-01', '2026-12-15', '2026-12-29', '2027-01-12', '2027-01-26'], 'EUR', 100],
        'monthly' => ['months', ['2026-12-07', '2027-01-07', '2027-02-07', '2027-03-07', '2027-04-07', '2027-05-07'], 'EUR', 100],
        'yearly' => ['years', ['2027-06-07', '2028-06-07', '2029-06-07', '2030-06-07', '2031-06-07', '2032-06-07'], 'EUR', 100],
        'monthly in yen' => ['months', ['2026-12-07', '2027-01-07', '2027-02-07', '2027-03-07', '2027-04-07', '2027-05-07'], 'JPY', 10000],
    ];

    // Per 100 of the plan's amount: a larger amount, one with a smaller last saving, one above
    // what is left, a raised goal, a goal whose leftover folds in, and a lowered goal
    $changes = [
        'amount 150' => [ReplanMode::Amount, 1.5],
        'amount 70' => [ReplanMode::Amount, 0.7],
        'amount 1000' => [ReplanMode::Amount, 10],
        'goal 900' => [ReplanMode::Goal, 9],
        'goal 620' => [ReplanMode::Goal, 6.2],
        'goal 350' => [ReplanMode::Goal, 3.5],
    ];

    $cases = [];

    foreach ($plans as $planName => $plan) {
        foreach ($changes as $changeName => [$mode, $factor]) {
            $cases["$planName, $changeName"] = [...$plan, $mode, (string) (int) ($plan[3] * $factor)];
        }
    }

    return $cases;
});

it('writes a lowered goal to uptodate_final_total and records one goal_changed event', function () {
    $piggyBank = replanLaptop();

    replanApply($piggyBank, ReplanMode::Goal, '2800');
    $piggyBank = $piggyBank->fresh();

    $events = $piggyBank->events()->get();

    expect((float) $piggyBank->uptodate_final_total)->toBe(2800.0)
        ->and((float) $piggyBank->getRawOriginal('final_total'))->toBe(3000.0)
        ->and($piggyBank->status)->toBe('active')
        ->and(array_column(replanStoredRows($piggyBank), 'amount'))->toBe(['250.00', '250.00', '250.00', '250.00', '250.00', '300.00'])
        ->and($events)->toHaveCount(1)
        ->and($events[0]->event_type)->toBe(PiggyBankEventType::GoalChanged)
        ->and($events[0]->old_values)->toBe(['goal' => 3000])
        ->and($events[0]->new_values)->toBe(['goal' => 2800])
        ->and($events[0]->context)->toBe(['reason' => 'user_edit']);
});

it('writes a raised goal and leaves the original goal alone', function () {
    $piggyBank = replanLaptop();

    replanApply($piggyBank, ReplanMode::Goal, '3500');
    $piggyBank = $piggyBank->fresh();

    expect((float) $piggyBank->uptodate_final_total)->toBe(3500.0)
        ->and((float) $piggyBank->getRawOriginal('final_total'))->toBe(3000.0)
        ->and(replanStoredRows($piggyBank))->toHaveCount(9)
        ->and($piggyBank->events()->where('event_type', PiggyBankEventType::GoalChanged)->count())->toBe(1);
});

it('records no event for an amount change', function () {
    $piggyBank = replanLaptop();

    replanApply($piggyBank, ReplanMode::Amount, '400');
    $piggyBank = $piggyBank->fresh();

    expect($piggyBank->events()->count())->toBe(0)
        ->and($piggyBank->uptodate_final_total)->toBeNull()
        ->and(array_column(replanStoredRows($piggyBank), 'amount'))->toBe(['400.00', '400.00', '400.00', '400.00', '150.00']);
});

it('records no goal event when an uneven plan is evened out at the same goal', function () {
    $piggyBank = replanPiggyBank([['2026-12-07', 300], ['2027-01-07', 300], ['2027-02-07', 200], ['2027-03-07', 200]], 1000);

    replanApply($piggyBank, ReplanMode::Goal, '1000');
    $piggyBank = $piggyBank->fresh();

    expect($piggyBank->events()->count())->toBe(0)
        ->and($piggyBank->uptodate_final_total)->toBeNull()
        ->and(array_column(replanStoredRows($piggyBank), 'amount'))->toBe(['300.00', '300.00', '300.00', '100.00']);
});

it('finishes the piggy bank through the normal finish for a goal at or below what is saved', function (string $goal) {
    $piggyBank = replanLaptop();
    $pendingIds = replanPendingIds($piggyBank);

    $plan = replanApply($piggyBank, ReplanMode::Goal, $goal);
    $piggyBank = $piggyBank->fresh();

    $events = $piggyBank->events()->orderBy('id')->get();

    expect($plan->outcome)->toBe(ReplanOutcome::Completes)
        ->and($piggyBank->status)->toBe('done')
        ->and($piggyBank->actual_completed_at)->not->toBeNull()
        ->and((float) $piggyBank->uptodate_final_total)->toBe((float) $goal)
        ->and((float) $piggyBank->getRawOriginal('final_total'))->toBe(3000.0)
        ->and(replanPendingIds($piggyBank))->toBe($pendingIds)
        ->and($piggyBank->scheduledSavings()->where('archived', true)->count())->toBe(0)
        ->and($events->pluck('event_type')->all())->toBe([PiggyBankEventType::GoalChanged, PiggyBankEventType::Completed])
        ->and($events[0]->context)->toBe(['reason' => 'user_edit'])
        ->and($events[1]->actor_type)->toBe(PiggyBankEventActor::System);
})->with(['below what is saved' => '1200', 'exactly what is saved' => '1250']);

it('writes nothing and carries the fresh plan when the plan changed since the preview', function (ReplanMode $mode, string $value, Closure $change, int|string $now = 0) {
    $piggyBank = $mode === ReplanMode::Amount && $now !== 0
        ? replanPiggyBank([['2026-11-14', 100], ['2026-11-15', 100], ['2026-11-16', 100]], 300, 'days')
        : replanLaptop();
    $stale = replanPlan($piggyBank, $mode, $value);

    $change($piggyBank);
    if ($now !== 0) {
        Carbon::setTestNow($now);
    }
    $before = replanSnapshot($piggyBank);

    try {
        app(ScheduleRecalculationService::class)->apply($piggyBank->fresh(), $mode, $value, $stale->fingerprint());
        $this->fail('The stale plan was written.');
    } catch (StalePlanException $exception) {
        expect($exception->plan->fingerprint())->not->toBe($stale->fingerprint())
            ->and($exception->plan->fingerprint())->toBe(replanPlan($piggyBank, $mode, $value)->fingerprint());
    }

    expect(replanSnapshot($piggyBank))->toBe($before);
})->with([
    'a saving was marked as saved' => [ReplanMode::Amount, '400', function (PiggyBank $piggyBank) {
        $saving = $piggyBank->scheduledSavings()->where('saving_number', 6)->firstOrFail();
        $saving->update(['status' => 'saved', 'saved_amount' => 250]);
        $piggyBank->transactions()->create([
            'user_id' => $piggyBank->user_id, 'scheduled_saving_id' => $saving->id, 'type' => 'scheduled_add', 'amount' => 250,
        ]);
    }],
    'money was added' => [ReplanMode::Amount, '400', fn (PiggyBank $piggyBank) => replanAddMoney($piggyBank, 10)],
    'the saver\'s midnight passed' => [ReplanMode::Amount, '150', fn (PiggyBank $piggyBank) => null, '2026-11-14 00:00:01'],
    'money was added to a plan that completes' => [ReplanMode::Goal, '1200', fn (PiggyBank $piggyBank) => replanAddMoney($piggyBank, 10)],
    'a goal change after money was added' => [ReplanMode::Goal, '2800', fn (PiggyBank $piggyBank) => replanAddMoney($piggyBank, 10)],
]);

it('refuses to write a plan that changes nothing', function (ReplanMode $mode, string $value) {
    $piggyBank = replanLaptop();
    $before = replanSnapshot($piggyBank);

    expect(fn () => replanApply($piggyBank, $mode, $value))
        ->toThrow(InvalidArgumentException::class, __('This is already your plan.'))
        ->and(replanSnapshot($piggyBank))->toBe($before);
})->with([
    'the amount the plan already has' => [ReplanMode::Amount, '250'],
    'the goal the plan already has' => [ReplanMode::Goal, '3000'],
]);

it('refuses to write to a piggy bank that is not an active scheduled one', function (array $attributes) {
    $piggyBank = replanLaptop();
    $fingerprint = replanPlan($piggyBank, ReplanMode::Amount, '400')->fingerprint();
    $piggyBank->update($attributes);
    $before = replanSnapshot($piggyBank);

    expect(fn () => replanApply($piggyBank, ReplanMode::Amount, '400', $fingerprint))
        ->toThrow(InvalidArgumentException::class, __('piggy_bank_not_active'))
        ->and(replanSnapshot($piggyBank))->toBe($before);
})->with([
    'paused' => [['status' => 'paused']],
    'done' => [['status' => 'done']],
    'cancelled' => [['status' => 'cancelled']],
    'classic' => [['type' => 'classic']],
]);

it('gives a second re-plan a higher version and leaves the first one\'s savings archived', function () {
    $piggyBank = replanLaptop();

    replanApply($piggyBank, ReplanMode::Amount, '400');
    $second = replanApply($piggyBank, ReplanMode::Goal, '3200');
    $piggyBank = $piggyBank->fresh();

    // 1,950 left at the usual 400: four of 400 and a last 350
    expect(array_column(replanStoredRows($piggyBank), 'amount'))->toBe(['400.00', '400.00', '400.00', '400.00', '350.00'])
        ->and($piggyBank->scheduledSavings()->where('status', 'pending')->active()->pluck('recalculation_version')->unique()->all())->toBe([3])
        ->and($piggyBank->scheduledSavings()->where('archived', true)->count())->toBe(12)
        ->and(array_column($second->rows, 'saving_number'))->toBe([18, 19, 20, 21, 22])
        ->and($piggyBank->scheduledSavings()->where('status', 'saved')->count())->toBe(5);
});
