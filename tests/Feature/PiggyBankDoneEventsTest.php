<?php

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The three ways a piggy bank becomes done each write one event (#472): marked done by
 * hand, emptied (#594), and completed by the app when nothing is left to save. Each
 * carries the balance and goal at that moment, so a goal finished at 10% stays
 * distinguishable from one finished at 100%. A refused action writes nothing.
 */

function doneEventDeposit(PiggyBank $piggyBank, float $amount): void
{
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => $amount,
    ]);
}

it('records a goal marked done short of its target with the balance at that moment', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'starting_amount' => 0,
        'final_total' => 1000,
        'uptodate_final_total' => null,
    ]);
    doneEventDeposit($piggyBank, 100);

    actingAs($user)->patchJson("/en/piggy-banks/{$piggyBank->id}/update-status-done")->assertOk();

    expect(PiggyBankEvent::sole())
        ->event_type->toBe(PiggyBankEventType::MarkedDone)
        ->actor_user_id->toBe($user->id)
        ->actor_type->toBe(PiggyBankEventActor::User)
        ->old_values->toEqual(['status' => 'active'])
        ->new_values->toEqual(['status' => 'done'])
        ->context->toEqual(['balance' => 100, 'goal' => 1000, 'remaining_amount' => 900]);
});

it('records nothing when marking done is refused or forbidden', function () {
    $user = User::factory()->create();
    $done = PiggyBank::factory()->for($user)->create(['status' => 'done']);
    $someoneElses = PiggyBank::factory()->create(['status' => 'active']);

    actingAs($user)->patchJson("/en/piggy-banks/{$done->id}/update-status-done")->assertStatus(400);
    actingAs($user)->patchJson("/en/piggy-banks/{$someoneElses->id}/update-status-done")->assertForbidden();

    expect(PiggyBankEvent::count())->toBe(0);
});

it('records an emptied classic piggy bank with the amount withdrawn and the goal', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(500)->create(['currency' => 'USD']);
    doneEventDeposit($piggyBank, 140);

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/{$piggyBank->id}/empty")
        ->assertSuccessful();

    expect(PiggyBankEvent::sole())
        ->event_type->toBe(PiggyBankEventType::Emptied)
        ->actor_user_id->toBe($user->id)
        ->old_values->toEqual(['status' => 'active'])
        ->new_values->toEqual(['status' => 'done'])
        ->context->toEqual(['withdrawn' => 140, 'goal' => 500]);
});

it('records nothing when emptying is refused', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    $emptyAlready = PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/{$emptyAlready->id}/empty")
        ->assertStatus(422);

    expect(PiggyBankEvent::count())->toBe(0);
});

it('records the app completing a piggy bank when its last saving is ticked', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'EUR',
        'selected_frequency' => 'months',
        'starting_amount' => 0,
        'final_total' => 100,
        'uptodate_final_total' => null,
    ]);
    $saving = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => now()->toDateString(),
        'status' => ScheduledSaving::STATUS_PENDING,
        'amount' => 100.00,
        'archived' => false,
    ]);

    actingAs($user)
        ->patchJson("/en/scheduled-savings/{$saving->id}", [
            'piggy_bank_id' => $piggyBank->id,
            'status' => 'saved',
            'amount' => 100,
        ])
        ->assertOk();

    expect($piggyBank->fresh()->status)->toBe('done')
        ->and(PiggyBankEvent::sole())
        ->event_type->toBe(PiggyBankEventType::Completed)
        ->actor_type->toBe(PiggyBankEventActor::System)
        ->actor_user_id->toBe($user->id)
        ->old_values->toEqual(['status' => 'active'])
        ->new_values->toEqual(['status' => 'done'])
        ->context->toEqual(['balance' => 100, 'goal' => 100, 'remaining_amount' => 0]);
});

it('records nothing when a saving is ticked and money is still left to save', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'EUR',
        'selected_frequency' => 'months',
        'starting_amount' => 0,
        'final_total' => 200,
        'uptodate_final_total' => null,
    ]);
    $saving = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => now()->toDateString(),
        'status' => ScheduledSaving::STATUS_PENDING,
        'amount' => 100.00,
        'archived' => false,
    ]);

    actingAs($user)
        ->patchJson("/en/scheduled-savings/{$saving->id}", [
            'piggy_bank_id' => $piggyBank->id,
            'status' => 'saved',
            'amount' => 100,
        ])
        ->assertOk();

    expect($piggyBank->fresh()->status)->toBe('active')
        ->and(PiggyBankEvent::count())->toBe(0);
});
