<?php

namespace Tests\Unit;

use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('final_total can be mass assigned when a piggy bank is created', function () {
    $user = User::factory()->create();
    $attributes = PiggyBank::factory()->make([
        'user_id' => $user->id,
        'final_total' => 1250.00,
        'starting_amount' => 250.00,
        'currency' => 'USD',
    ])->getAttributes();

    $piggyBank = PiggyBank::create($attributes);

    expect($piggyBank->fresh()->final_total)->toBe(1250.00);
});

test('createClassic writes final_total itself rather than relying on the column default', function () {
    $user = User::factory()->create();

    $piggyBank = PiggyBank::createClassic($user->id, ['name' => 'Jar', 'currency' => 'USD']);

    expect($piggyBank->getAttributes())->toHaveKey('final_total')
        ->and($piggyBank->fresh()->final_total)->toBe(0.0);
});

test('update refuses to change final_total on an existing piggy bank', function () {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1000.00,
        'starting_amount' => 0.00,
        'currency' => 'USD',
    ]);

    expect(fn () => $piggyBank->update(['final_total' => 1500.00]))->toThrow(LogicException::class);
    expect($piggyBank->fresh()->final_total)->toBe(1000.00);
});

test('property assignment refuses to change final_total on an existing piggy bank', function () {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1000.00,
        'starting_amount' => 0.00,
        'currency' => 'USD',
    ])->fresh();

    expect(function () use ($piggyBank) {
        $piggyBank->final_total = 1500.00;
    })->toThrow(LogicException::class);
});

test('writing the same final_total back is allowed', function () {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1000.00,
        'starting_amount' => 0.00,
        'currency' => 'USD',
    ])->fresh();

    $piggyBank->update(['final_total' => 1000, 'name' => 'Renamed']);

    expect($piggyBank->fresh()->name)->toBe('Renamed')
        ->and($piggyBank->fresh()->final_total)->toBe(1000.00);
});

test('a changed goal is written to uptodate_final_total and leaves the original alone', function () {
    $piggyBank = PiggyBank::factory()->create([
        'final_total' => 1000.00,
        'starting_amount' => 0.00,
        'currency' => 'USD',
    ]);

    $piggyBank->update(['uptodate_final_total' => 1500.00]);

    expect($piggyBank->fresh()->current_goal)->toBe(1500.00)
        ->and($piggyBank->fresh()->original_goal)->toBe(1000.00);
});
