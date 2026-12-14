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
function txnLinkScheduledPiggyBank(): array
{
    $owner = User::factory()->create();

    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => 'active',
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

function txnLinkMark(User $owner, PiggyBank $piggyBank, ScheduledSaving $saving, string $status, float $amount): void
{
    actingAs($owner)
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $saving->id]), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => $status,
            'amount' => $amount,
        ])
        ->assertSuccessful();
}

beforeEach(function () {
    app()->setLocale('en');
});

it('links the transaction to the instalment when a saving is marked as saved', function () {
    [$owner, $piggyBank, $saving] = txnLinkScheduledPiggyBank();

    txnLinkMark($owner, $piggyBank, $saving, 'saved', 100);

    $transaction = PiggyBankTransaction::query()->sole();

    // Guards the mass-assignment trap: scheduled_saving_id must be in $fillable, or the
    // relation's create() silently drops it and stores NULL with no error.
    expect($transaction->scheduled_saving_id)->toBe($saving->id)
        ->and($transaction->type)->toBe('scheduled_add')
        ->and((float) $transaction->amount)->toBe(100.0);
});

it('links the reversal to the same instalment when a saving is unmarked', function () {
    [$owner, $piggyBank, $saving] = txnLinkScheduledPiggyBank();

    txnLinkMark($owner, $piggyBank, $saving, 'saved', 100);
    txnLinkMark($owner, $piggyBank, $saving->fresh(), 'pending', 100);

    $transactions = PiggyBankTransaction::query()->orderBy('id')->get();

    // Corrections are compensating rows rather than edits, so both rows survive and both
    // must carry the link. A reversal that lost it would leave an orphan positive row.
    expect($transactions)->toHaveCount(2)
        ->and($transactions->pluck('scheduled_saving_id')->all())->toBe([$saving->id, $saving->id])
        ->and((float) $transactions[0]->amount)->toBe(100.0)
        ->and((float) $transactions[1]->amount)->toBe(-100.0);
});

it('resolves the link in both directions', function () {
    [$owner, $piggyBank, $saving] = txnLinkScheduledPiggyBank();

    txnLinkMark($owner, $piggyBank, $saving, 'saved', 100);

    $transaction = PiggyBankTransaction::query()->sole();

    expect($saving->fresh()->transactions)->toHaveCount(1)
        ->and($transaction->scheduledSaving->id)->toBe($saving->id);
});

it('leaves the link null for money moved by hand', function () {
    $owner = User::factory()->create();

    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'classic',
        'status' => 'active',
    ]);

    actingAs($owner)
        ->postJson(localizedRoute('localized.piggy-banks.add-remove-money', ['piggy_id' => $piggyBank->id]), [
            'type' => 'manual_add',
            'amount' => 50,
        ])
        // Without an X-Requested-With header the controller takes its redirect branch
        // rather than the JSON one, so a 302 here is the success path.
        ->assertRedirect(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]));

    // NULL is the normal case and carries meaning: this movement was not an instalment.
    // sole() also proves the write happened, so the redirect above was not a rejection.
    expect(PiggyBankTransaction::query()->sole()->scheduled_saving_id)->toBeNull();
});
