<?php

use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * Guards the scheduled branch of PiggyBankController::addOrRemoveMoney after #470.
 *
 * That branch decides the piggy bank's status from remaining_amount, which is now computed
 * on every read as current_goal minus balance. It used to call updateRemainingAmount()
 * first to refresh a stored copy; with the copy gone, the status decision has to stay
 * right with nothing refreshed in between.
 *
 * Every move here happens while the piggy bank is active, because the page locks a done
 * piggy bank. A withdrawal from a done piggy bank is reachable only by a hand-built
 * request, which is #469's subject and deliberately not pinned here.
 */
function postManualMoney(User $user, PiggyBank $piggyBank, string $type, float $amount): TestResponse
{
    return actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/{$piggyBank->id}/add-remove-money", [
            'type' => $type,
            'amount' => $amount,
        ]);
}

it('keeps a scheduled piggy bank active while money moves below the goal, then marks it done at the goal', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'TRY',
        'starting_amount' => 0,
        'final_total' => 1000,
    ]);

    postManualMoney($user, $piggyBank, 'manual_add', 500)
        ->assertOk()
        ->assertJson(['piggy_bank_status' => 'active']);
    expect($piggyBank->fresh()->remaining_amount)->toBe(500.0);

    postManualMoney($user, $piggyBank, 'manual_withdraw', 100)
        ->assertOk()
        ->assertJson(['piggy_bank_status' => 'active']);
    expect($piggyBank->fresh()->remaining_amount)->toBe(600.0)
        ->and($piggyBank->fresh()->actual_completed_at)->toBeNull();

    postManualMoney($user, $piggyBank, 'manual_add', 600)
        ->assertOk()
        ->assertJson(['piggy_bank_status' => 'done']);
    expect($piggyBank->fresh()->status)->toBe('done')
        ->and($piggyBank->fresh()->remaining_amount)->toBe(0.0)
        ->and($piggyBank->fresh()->actual_completed_at)->not->toBeNull();
});

it('judges the goal reached against an enlarged goal, not the original', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'TRY',
        'starting_amount' => 0,
        'final_total' => 1000,
        'uptodate_final_total' => 1300,
    ]);

    postManualMoney($user, $piggyBank, 'manual_add', 1000)
        ->assertOk()
        ->assertJson(['piggy_bank_status' => 'active']);
    expect($piggyBank->fresh()->remaining_amount)->toBe(300.0);

    postManualMoney($user, $piggyBank, 'manual_add', 300)
        ->assertOk()
        ->assertJson(['piggy_bank_status' => 'done']);
});
