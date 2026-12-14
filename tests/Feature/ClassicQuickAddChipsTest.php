<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Quick-add chips on the classic add-money form (#594): the last three distinct amounts
 * added, newest first, as buttons that fill the amount field. Assertions anchor on the
 * data-quick-amount attribute, never whole tags (dev-notes/testing-reference.md).
 */

function quickAddDeposit(PiggyBank $piggyBank, string $type, float $amount, string $createdAt): void
{
    // Through the factory: created_at is not fillable, so the relation would stamp it now
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $piggyBank->user_id,
        'type' => $type,
        'amount' => $amount,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
}

it('offers the last three distinct deposits, newest first, and never a withdrawal', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);

    quickAddDeposit($piggyBank, 'manual_add', 10.00, '2026-09-01 09:00:00');
    quickAddDeposit($piggyBank, 'manual_add', 25.50, '2026-09-02 09:00:00');
    quickAddDeposit($piggyBank, 'manual_add', 40.00, '2026-09-03 09:00:00');
    quickAddDeposit($piggyBank, 'manual_withdraw', -15.00, '2026-09-04 09:00:00');
    quickAddDeposit($piggyBank, 'manual_add', 25.50, '2026-09-05 09:00:00');

    expect(array_column($piggyBank->quickAddChips(), 'value'))->toBe(['25.50', '40.00', '10.00'])
        ->and($piggyBank->quickAddChips()[0]['label'])->toBe(MoneyFormatHelper::format(25.50, 'USD'));
});

it('offers whole amounts for a zero-decimal currency', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'XOF']);

    quickAddDeposit($piggyBank, 'manual_add', 5000.00, '2026-09-01 09:00:00');

    expect(array_column($piggyBank->quickAddChips(), 'value'))->toBe(['5000']);
});

it('renders the chips on the add-money form', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);
    quickAddDeposit($piggyBank, 'manual_add', 40.00, '2026-09-03 09:00:00');

    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('data-quick-amount="40.00"', false)
        ->assertSee('+ '.MoneyFormatHelper::format(40.00, 'USD'));
});

it('renders no chips on a new piggy bank or on a done one', function (string $status, bool $withDeposit) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD', 'status' => $status]);

    if ($withDeposit) {
        quickAddDeposit($piggyBank, 'manual_add', 40.00, '2026-09-03 09:00:00');
    }

    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertDontSee('data-quick-amount=', false);
})->with([
    'new, no deposits yet' => ['active', false],
    'done' => ['done', true],
]);

it('returns the fresh chips after a deposit so the form can redraw them', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);
    quickAddDeposit($piggyBank, 'manual_add', 40.00, '2026-09-03 09:00:00');

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", [
            'type' => 'manual_add',
            'amount' => '12.00',
        ])
        ->assertSuccessful()
        ->assertJsonPath('recent_deposits.0.value', '12.00')
        ->assertJsonPath('recent_deposits.1.value', '40.00');
});
