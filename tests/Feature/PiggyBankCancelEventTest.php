<?php

use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\User;
use App\Models\Vault;

use function Pest\Laravel\actingAs;

/*
 * Cancelling writes one event (#472) that keeps the status and the vault the piggy bank
 * had, since the cancel clears vault_id and nothing else remembers it. A refused or
 * forbidden cancel writes nothing.
 */

function cancelEventRequest(User $user, PiggyBank $piggyBank)
{
    return actingAs($user)->patchJson("/en/piggy-banks/{$piggyBank->id}/update-status-cancelled");
}

it('records the old status and vault of a cancelled piggy bank', function (string $type, string $status) {
    $user = User::factory()->create();
    $vault = Vault::factory()->for($user)->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => $type,
        'status' => $status,
        'vault_id' => $vault->id,
    ]);

    cancelEventRequest($user, $piggyBank)->assertOk();

    expect(PiggyBankEvent::sole())
        ->piggy_bank_id->toBe($piggyBank->id)
        ->event_type->toBe(PiggyBankEventType::Cancelled)
        ->actor_user_id->toBe($user->id)
        ->old_values->toEqual(['status' => $status, 'vault_id' => $vault->id])
        ->new_values->toEqual(['status' => 'cancelled', 'vault_id' => null])
        ->and($piggyBank->fresh()->vault_id)->toBeNull();
})->with([
    'scheduled, active' => ['scheduled', 'active'],
    'scheduled, paused' => ['scheduled', 'paused'],
    'classic, active' => ['classic', 'active'],
]);

it('records a null vault for a piggy bank that was in no vault', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create(['status' => 'active', 'vault_id' => null]);

    cancelEventRequest($user, $piggyBank)->assertOk();

    expect(PiggyBankEvent::sole()->old_values)->toEqual(['status' => 'active', 'vault_id' => null]);
});

it('records nothing when a cancel is refused or forbidden', function () {
    $user = User::factory()->create();
    $done = PiggyBank::factory()->for($user)->create(['status' => 'done']);
    $cancelled = PiggyBank::factory()->for($user)->create(['status' => 'cancelled']);
    $someoneElses = PiggyBank::factory()->create(['status' => 'active']);

    cancelEventRequest($user, $done)->assertStatus(400);
    cancelEventRequest($user, $cancelled)->assertStatus(400);
    cancelEventRequest($user, $someoneElses)->assertForbidden();

    expect(PiggyBankEvent::count())->toBe(0);
});
