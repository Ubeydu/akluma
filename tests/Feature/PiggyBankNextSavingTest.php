<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;

/**
 * Guards #865: PiggyBank::nextSaving() is the pending, non-archived saving with the earliest
 * due date, the first saving Add Money pays and the amount of the money card's quick chip.
 */

/**
 * A monthly scheduled piggy bank of €100 savings, one per date, numbered in the given order.
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<int, string>  $dates
 */
function nextSavingPiggyBank(array $dates): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => User::factory()->create()->id,
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'EUR',
        'selected_frequency' => 'months',
        'starting_amount' => 0,
        'final_total' => 100 * count($dates),
    ]);

    foreach (array_values($dates) as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => ScheduledSaving::STATUS_PENDING,
            'amount' => 100.00,
            'archived' => false,
        ]);
    }

    return $piggyBank;
}

it('returns the pending saving due first', function () {
    $piggyBank = nextSavingPiggyBank(['2026-10-23', '2026-11-23', '2026-12-23']);

    expect($piggyBank->nextSaving()->saving_number)->toBe(1);
});

it('orders by due date, not by saving number', function () {
    $piggyBank = nextSavingPiggyBank(['2026-12-23', '2026-08-23', '2026-11-23']);

    expect($piggyBank->nextSaving()->saving_number)->toBe(2);
});

it('breaks a same-day tie by saving number', function () {
    $piggyBank = nextSavingPiggyBank(['2026-10-23', '2026-10-23']);

    expect($piggyBank->nextSaving()->saving_number)->toBe(1);
});

it('ignores an earlier saving that is not pending', function (array $attributes) {
    $piggyBank = nextSavingPiggyBank(['2026-10-23', '2026-11-23']);

    ScheduledSaving::factory()->create(array_merge([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 3,
        'saving_date' => '2026-09-23',
        'amount' => 100.00,
    ], $attributes));

    expect($piggyBank->nextSaving()->saving_number)->toBe(1);
})->with([
    'saved' => [['status' => ScheduledSaving::STATUS_SAVED, 'archived' => false]],
    'skipped' => [['status' => ScheduledSaving::STATUS_SKIPPED, 'archived' => false]],
    'archived' => [['status' => ScheduledSaving::STATUS_PENDING, 'archived' => true]],
]);

it('returns null when no saving is pending', function () {
    $piggyBank = nextSavingPiggyBank(['2026-10-23', '2026-11-23']);
    $piggyBank->scheduledSavings()->update(['status' => ScheduledSaving::STATUS_SAVED]);

    expect($piggyBank->nextSaving())->toBeNull();
});
