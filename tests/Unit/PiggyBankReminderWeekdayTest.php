<?php

namespace Tests\Unit;

use App\Models\PiggyBank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('reminder weekday defaults to null', function () {
    $piggyBank = PiggyBank::factory()->create();

    expect($piggyBank->fresh()->reminder_weekday)->toBeNull();
});

test('reminder weekday is mass assignable and read back as an integer', function () {
    $piggyBank = PiggyBank::factory()->create(['reminder_weekday' => '5']);

    expect($piggyBank->fresh()->reminder_weekday)->toBe(5);
});
