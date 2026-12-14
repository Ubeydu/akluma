<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;

it('stores and reads back the skipped status', function () {
    $saving = ScheduledSaving::factory()->create([
        'status' => ScheduledSaving::STATUS_SKIPPED,
    ]);

    expect($saving->fresh()->status)->toBe('skipped');
});

it('still defaults a new saving to pending', function () {
    $piggyBank = PiggyBank::factory()->create(['type' => 'scheduled']);

    $saving = $piggyBank->scheduledSavings()->create([
        'saving_number' => 1,
        'amount' => 100.00,
        'saving_date' => '2026-10-23',
    ]);

    expect($saving->fresh()->status)->toBe(ScheduledSaving::STATUS_PENDING);
});

it('builds a skipped saving from the factory state', function () {
    $saving = ScheduledSaving::factory()->skipped()->create();

    expect($saving->fresh()->status)->toBe(ScheduledSaving::STATUS_SKIPPED);
});
