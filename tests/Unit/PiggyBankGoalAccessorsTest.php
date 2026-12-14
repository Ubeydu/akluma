<?php

namespace Tests\Unit;

use App\Models\PiggyBank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('original goal is the final total set at creation', function () {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1250.00,
        'starting_amount' => 250.00,
        'currency' => 'USD',
    ]);

    expect($piggyBank->original_goal)->toBe(1250.00)
        ->and($piggyBank->original_goal)->toBe($piggyBank->final_total);
});

test('current goal falls back to the original goal when never recalculated', function () {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1000.00,
        'starting_amount' => 0.00,
        'currency' => 'USD',
    ]);

    expect($piggyBank->uptodate_final_total)->toBeNull()
        ->and($piggyBank->current_goal)->toBe(1000.00);
});

test('current goal is the recalculated goal once one is stored', function () {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1000.00,
        'starting_amount' => 0.00,
        'uptodate_final_total' => 1300.00,
        'currency' => 'USD',
    ]);

    expect($piggyBank->fresh()->current_goal)->toBe(1300.00)
        ->and($piggyBank->fresh()->original_goal)->toBe(1000.00);
});

test('goals are zero for a classic piggy bank', function () {
    $piggyBank = PiggyBank::factory()->classic()->create(['currency' => 'USD']);

    expect($piggyBank->original_goal)->toBe(0.0)
        ->and($piggyBank->current_goal)->toBe(0.0);
});

test('a classic piggy bank without a target has nothing remaining and no target', function () {
    $piggyBank = PiggyBank::factory()->classic()->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => 60.00,
    ]);

    expect($piggyBank->remaining_amount)->toBe(0.0)
        ->and($piggyBank->hasTarget())->toBeFalse()
        ->and($piggyBank->hasReachedTarget())->toBeFalse();
});

test('a classic target is the current goal and drives the remaining amount', function () {
    $piggyBank = PiggyBank::factory()->classic()->withTarget(100.00)->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => 60.00,
    ]);

    expect($piggyBank->fresh()->current_goal)->toBe(100.00)
        ->and($piggyBank->fresh()->original_goal)->toBe(0.0)
        ->and($piggyBank->fresh()->remaining_amount)->toBe(40.00)
        ->and($piggyBank->fresh()->hasTarget())->toBeTrue();
});

test('the remaining amount goes negative once a classic target is passed', function () {
    $piggyBank = PiggyBank::factory()->classic()->withTarget(100.00)->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => 130.00,
    ]);

    expect($piggyBank->fresh()->remaining_amount)->toBe(-30.00);
});

test('a classic target counts as reached from the target amount upwards', function (float $saved, bool $reached) {
    $piggyBank = PiggyBank::factory()->classic()->withTarget(100.00)->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => $saved,
    ]);

    expect($piggyBank->fresh()->hasReachedTarget())->toBe($reached);
})->with([
    'just below' => [99.99, false],
    'exactly at' => [100.00, true],
    'above' => [130.00, true],
]);

test('progress is a whole percentage capped at 100 and floored at 0', function (float $saved, int $percent) {
    $piggyBank = PiggyBank::factory()->classic()->withTarget(200.00)->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => $saved < 0 ? 'manual_withdraw' : 'manual_add',
        'amount' => $saved,
    ]);

    expect($piggyBank->fresh()->progressPercent())->toBe($percent);
})->with([
    'nothing saved' => [0.00, 0],
    'a third' => [66.00, 33],
    'rounded half up' => [101.00, 51],
    'one short of the target stays at 99' => [199.00, 99],
    'exactly the target' => [200.00, 100],
    'past the target' => [500.00, 100],
    'negative balance' => [-10.00, 0],
]);

test('progress is 0 without a target', function () {
    $piggyBank = PiggyBank::factory()->classic()->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => 60.00,
    ]);

    expect($piggyBank->fresh()->progressPercent())->toBe(0);
});

test('a scheduled piggy bank has progress towards its current goal', function (float $saved, int $percent) {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1000.00,
        'starting_amount' => 0.00,
        'uptodate_final_total' => 2000.00,
        'currency' => 'USD',
    ]);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => $saved < 0 ? 'manual_withdraw' : 'scheduled_add',
        'amount' => $saved,
    ]);

    expect($piggyBank->fresh()->progressPercent())->toBe($percent);
})->with([
    'nothing saved' => [0.00, 0],
    'against the changed goal, not the original' => [1000.00, 50],
    'almost there stays at 99' => [1999.00, 99],
    'exactly the goal' => [2000.00, 100],
    'past the goal' => [2600.00, 100],
    'negative balance' => [-50.00, 0],
]);

test('a scheduled piggy bank ignores classic_target', function () {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1000.00,
        'starting_amount' => 0.00,
        'classic_target' => 50.00,
        'currency' => 'USD',
    ]);

    expect($piggyBank->fresh()->current_goal)->toBe(1000.00)
        ->and($piggyBank->fresh()->hasTarget())->toBeFalse();
});

test('balance is zero with no transactions', function () {
    $piggyBank = PiggyBank::factory()->create(['currency' => 'USD']);

    expect($piggyBank->balance)->toBe(0.0);
});

test('balance sums every ledger row including negative ones', function () {
    $piggyBank = PiggyBank::factory()->create(['currency' => 'USD']);

    foreach ([['scheduled_add', 100.00], ['manual_add', 50.50], ['manual_withdraw', -30.25]] as [$type, $amount]) {
        $piggyBank->transactions()->create([
            'user_id' => $piggyBank->user_id,
            'type' => $type,
            'amount' => $amount,
        ]);
    }

    expect($piggyBank->balance)->toBe(120.25);
});

test('actual_final_total_saved still returns the balance', function () {
    $piggyBank = PiggyBank::factory()->create(['currency' => 'USD']);

    $piggyBank->transactions()->create([
        'user_id' => $piggyBank->user_id,
        'type' => 'scheduled_add',
        'amount' => 400.00,
    ]);

    expect($piggyBank->actual_final_total_saved)->toBe(400.00)
        ->and($piggyBank->actual_final_total_saved)->toBe($piggyBank->balance);
});
