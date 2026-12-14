<?php

namespace Tests\Unit;

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * A scheduled piggy bank with one saving per row, numbered and dated in the order given.
 *
 * @param  array<int, array<string, mixed>>  $rows  Attributes per saving; amount is required
 */
function piggyBankWithSavings(array $rows): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create(['currency' => 'EUR']);

    foreach ($rows as $offset => $row) {
        ScheduledSaving::factory()->create(array_merge([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => now()->addMonths($offset + 1)->toDateString(),
        ], $row));
    }

    return $piggyBank;
}

it('is the amount most pending savings have', function () {
    $piggyBank = piggyBankWithSavings([
        ['amount' => 310],
        ['amount' => 275],
        ['amount' => 275],
        ['amount' => 275],
        ['amount' => 140],
    ]);

    expect($piggyBank->usualSavingAmount())->toBe('275.00');
});

it('takes the amount that comes first in due-date order on a tie', function () {
    $piggyBank = piggyBankWithSavings([
        ['amount' => 584, 'saving_date' => now()->addMonths(3)->toDateString()],
        ['amount' => 584, 'saving_date' => now()->addMonths(4)->toDateString()],
        ['amount' => 583, 'saving_date' => now()->addMonths(1)->toDateString()],
        ['amount' => 583, 'saving_date' => now()->addMonths(2)->toDateString()],
    ]);

    expect($piggyBank->usualSavingAmount())->toBe('583.00');
});

it('breaks a same-day tie by the saving number', function () {
    $sameDay = now()->addMonth()->toDateString();

    $piggyBank = piggyBankWithSavings([
        ['amount' => 120, 'saving_date' => $sameDay],
        ['amount' => 90, 'saving_date' => $sameDay],
    ]);

    expect($piggyBank->usualSavingAmount())->toBe('120.00');
});

it('counts only pending savings that are not archived', function () {
    $piggyBank = piggyBankWithSavings([
        ['amount' => 400, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 400, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 400, 'status' => ScheduledSaving::STATUS_SKIPPED],
        ['amount' => 400, 'archived' => true],
        ['amount' => 400, 'archived' => true],
        ['amount' => 250],
        ['amount' => 250],
        ['amount' => 300],
    ]);

    expect($piggyBank->usualSavingAmount())->toBe('250.00');
});

it('is the amount the saver chose last when one saving is pending', function () {
    $piggyBank = piggyBankWithSavings([
        ['amount' => 400, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 400, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 400, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 400, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 150],
    ]);

    expect($piggyBank->usualSavingAmount())->toBe('400.00')
        ->and($piggyBank->periodicSavingAmount())->toBe(400.0);
});

it('reads the newest generation when one saving is pending after a recalculation', function () {
    $piggyBank = piggyBankWithSavings([
        ['amount' => 250, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 250, 'archived' => true],
        ['amount' => 400, 'status' => ScheduledSaving::STATUS_SAVED, 'recalculation_version' => 2],
        ['amount' => 200, 'recalculation_version' => 2],
    ]);

    expect($piggyBank->usualSavingAmount())->toBe('400.00');
});

it('is null when nothing is pending', function () {
    $piggyBank = piggyBankWithSavings([
        ['amount' => 250, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 250, 'archived' => true],
    ]);

    expect($piggyBank->usualSavingAmount())->toBeNull();
});

it('keeps the cents of an amount', function () {
    $piggyBank = piggyBankWithSavings([
        ['amount' => 83.33],
        ['amount' => 83.33],
        ['amount' => 83.34],
    ]);

    expect($piggyBank->usualSavingAmount())->toBe('83.33');
});

it('gives the range of the pending amounts when they differ, leaving the last saving out', function (array $amounts, ?array $range) {
    $piggyBank = piggyBankWithSavings(array_map(fn (int|float $amount) => ['amount' => $amount], $amounts));

    expect($piggyBank->pendingSavingAmountRange())->toBe($range);
})->with([
    'all the same' => [[250, 250, 250], null],
    'a smaller last saving' => [[150, 150, 150, 100], null],
    'a folded last saving' => [[250, 250, 300], null],
    'a spread skip' => [[275, 275, 275, 275, 250, 250, 250], ['250.00', '275.00']],
    'three amounts and a smaller last one' => [[310, 275, 290, 140], ['275.00', '310.00']],
    'two pending savings' => [[250, 300], null],
    'one pending saving' => [[250], null],
    'none' => [[], null],
]);

it('reads the range from pending, non-archived savings only', function () {
    $piggyBank = piggyBankWithSavings([
        ['amount' => 500, 'status' => ScheduledSaving::STATUS_SAVED],
        ['amount' => 900, 'archived' => true],
        ['amount' => 250],
        ['amount' => 250],
        ['amount' => 250],
    ]);

    expect($piggyBank->pendingSavingAmountRange())->toBeNull();
});
