<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * A ledger row names the person who moved the money (#576). Deleting that person's
 * account keeps the row, with user_id set to null, so a piggy bank someone else owns
 * keeps its balance. Deleting the owner still removes their piggy banks and rows.
 */

it('keeps a deleted user\'s rows in someone else\'s piggy bank and the balance with them', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $owner->id,
        'type' => 'manual_add',
        'amount' => 300,
    ]);

    $saver = User::factory()->create();
    $saversRow = PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $saver->id,
        'type' => 'manual_add',
        'amount' => 200,
    ]);

    expect($piggyBank->fresh()->balance)->toEqual(500);

    actingAs($saver)
        ->delete('/en/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors();

    expect(User::find($saver->id))->toBeNull()
        ->and($saversRow->fresh())->not->toBeNull()
        ->and($saversRow->fresh()->user_id)->toBeNull()
        ->and($piggyBank->fresh()->balance)->toEqual(500);
});

it('still removes the owner\'s piggy banks and their rows when the owner deletes their account', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();
    $row = PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $owner->id,
        'type' => 'manual_add',
        'amount' => 300,
    ]);

    actingAs($owner)
        ->delete('/en/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors();

    expect(PiggyBank::find($piggyBank->id))->toBeNull()
        ->and(PiggyBankTransaction::find($row->id))->toBeNull();
});
