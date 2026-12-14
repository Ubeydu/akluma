<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @return array{0: User, 1: PiggyBank, 2: ScheduledSaving}
 */
function authzVictimPiggyBank(string $status = 'active'): array
{
    $owner = User::factory()->create();

    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => $status,
    ]);

    $saving = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-09-30',
        'status' => 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    return [$owner, $piggyBank, $saving];
}

beforeEach(function () {
    app()->setLocale('en');
});

it('forbids a non-owner from pausing someone elses piggy bank', function () {
    [, $piggyBank] = authzVictimPiggyBank();
    $attacker = User::factory()->create();

    actingAs($attacker)
        ->patchJson(localizedRoute('localized.piggy-banks.pause', ['piggy_id' => $piggyBank->id]))
        ->assertForbidden();

    expect($piggyBank->fresh()->status)->toBe('active');
});

it('forbids a non-owner from resuming someone elses piggy bank', function () {
    [, $piggyBank, $saving] = authzVictimPiggyBank('paused');
    $attacker = User::factory()->create();

    actingAs($attacker)
        ->patchJson(localizedRoute('localized.piggy-banks.resume', ['piggy_id' => $piggyBank->id]))
        ->assertForbidden();

    expect($piggyBank->fresh()->status)->toBe('paused')
        ->and($saving->fresh()->saving_date->toDateString())->toBe('2026-09-30');
});

it('forbids a non-owner from reading someone elses schedule', function () {
    [, $piggyBank] = authzVictimPiggyBank();
    $attacker = User::factory()->create();

    actingAs($attacker)
        ->get(localizedRoute('localized.piggy-banks.schedule', ['piggy_id' => $piggyBank->id]))
        ->assertForbidden();
});

it('forbids a non-owner from marking someone elses scheduled saving', function () {
    [, $piggyBank, $saving] = authzVictimPiggyBank();
    $attacker = User::factory()->create();

    actingAs($attacker)
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $saving->id]), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => 'saved',
            'amount' => 100,
        ])
        ->assertForbidden();
});

it('writes nothing at all when a non-owner is rejected', function () {
    [, $piggyBank, $saving] = authzVictimPiggyBank();
    $attacker = User::factory()->create();

    $transactionsBefore = PiggyBankTransaction::count();

    actingAs($attacker)
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $saving->id]), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => 'saved',
            'amount' => 100,
        ])
        ->assertForbidden();

    expect(PiggyBankTransaction::count())->toBe($transactionsBefore)
        ->and($saving->fresh()->status)->toBe('pending')
        ->and($saving->fresh()->saved_amount)->toBeNull()
        ->and($piggyBank->fresh()->status)->toBe('active');
});

it('rejects a request whose body names a different piggy bank than the bound saving', function () {
    [, $victimPiggyBank] = authzVictimPiggyBank();

    $attacker = User::factory()->create();
    $attackerPiggyBank = PiggyBank::factory()->create([
        'user_id' => $attacker->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => 'active',
    ]);
    $attackerSaving = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $attackerPiggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-09-30',
        'status' => 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    // The body names the victim's piggy bank while the bound saving belongs to the attacker.
    // The mismatch is refused outright rather than silently resolved in the attacker's
    // favour, so neither piggy bank is touched.
    actingAs($attacker)
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $attackerSaving->id]), [
            'piggy_bank_id' => $victimPiggyBank->id,
            'status' => 'saved',
            'amount' => 100,
        ])
        ->assertForbidden();

    expect($victimPiggyBank->transactions()->count())->toBe(0)
        ->and($attackerPiggyBank->transactions()->count())->toBe(0)
        ->and($attackerSaving->fresh()->status)->toBe('pending');
});

it('still lets the owner mark their own scheduled saving', function () {
    [$owner, $piggyBank, $saving] = authzVictimPiggyBank();

    actingAs($owner)
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $saving->id]), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => 'saved',
            'amount' => 100,
        ])
        ->assertSuccessful();

    expect($saving->fresh()->status)->toBe('saved')
        ->and($piggyBank->transactions()->count())->toBe(1);
});

it('still lets the owner pause and read their own schedule', function () {
    [$owner, $piggyBank] = authzVictimPiggyBank();

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.schedule', ['piggy_id' => $piggyBank->id]))
        ->assertSuccessful();

    actingAs($owner)
        ->patchJson(localizedRoute('localized.piggy-banks.pause', ['piggy_id' => $piggyBank->id]))
        ->assertSuccessful();

    expect($piggyBank->fresh()->status)->toBe('paused');
});
