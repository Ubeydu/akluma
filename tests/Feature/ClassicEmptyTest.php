<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Empty (#594): one manual_withdraw of the whole balance, the status set to done, and a
 * summary returned once. It works with or without a target and refuses anything that is
 * not an active classic piggy bank holding money, writing nothing when it refuses.
 */

function emptyTestDeposit(PiggyBank $piggyBank, string $type, float $amount, string $createdAt): void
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

function emptyTestRequest(User $user, PiggyBank $piggyBank)
{
    return actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/empty");
}

it('takes out the whole balance, marks the piggy bank done and returns a summary', function (?float $target) {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'UTC']);
    $factory = PiggyBank::factory()->for($user)->classic();
    $piggyBank = ($target === null ? $factory : $factory->withTarget($target))->create(['currency' => 'USD']);

    emptyTestDeposit($piggyBank, 'manual_add', 100.00, '2026-09-01 09:00:00');
    emptyTestDeposit($piggyBank, 'manual_add', 60.00, '2026-09-05 09:00:00');
    emptyTestDeposit($piggyBank, 'manual_withdraw', -20.00, '2026-09-06 09:00:00');

    emptyTestRequest($user, $piggyBank)
        ->assertSuccessful()
        ->assertJsonPath('summary.taken_out', MoneyFormatHelper::format(140.00, 'USD'))
        ->assertJsonPath('summary.deposits', 2)
        ->assertJsonPath('summary.saving_since', '01 September 2026');

    $piggyBank->refresh();

    expect($piggyBank->balance)->toBe(0.0)
        ->and($piggyBank->status)->toBe('done')
        ->and($piggyBank->actual_completed_at)->not->toBeNull()
        ->and((float) $piggyBank->transactions()->latest('id')->value('amount'))->toBe(-140.00)
        ->and($piggyBank->transactions()->latest('id')->value('type'))->toBe('manual_withdraw');
})->with([
    'without a target' => [null],
    'with a target' => [500.00],
]);

it('refuses to empty a piggy bank with nothing in it', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);

    emptyTestRequest($user, $piggyBank)
        ->assertStatus(422)
        ->assertJsonPath('message', __('classic_empty_nothing'));

    expect($piggyBank->fresh()->status)->toBe('active')
        ->and($piggyBank->transactions()->count())->toBe(0);
});

it('refuses to empty a done or cancelled classic piggy bank', function (string $status) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD']);
    emptyTestDeposit($piggyBank, 'manual_add', 50.00, '2026-09-01 09:00:00');
    $piggyBank->update(['status' => $status]);

    emptyTestRequest($user, $piggyBank)
        ->assertStatus(422)
        ->assertJsonPath('message', __('classic_money_locked_status'));

    expect($piggyBank->transactions()->count())->toBe(1)
        ->and($piggyBank->fresh()->status)->toBe($status);
})->with(['done', 'cancelled']);

it('refuses to empty a scheduled piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create(['type' => 'scheduled', 'status' => 'active', 'currency' => 'USD']);
    emptyTestDeposit($piggyBank, 'manual_add', 50.00, '2026-09-01 09:00:00');

    emptyTestRequest($user, $piggyBank)
        ->assertStatus(422)
        ->assertJsonPath('message', __('classic_empty_only_classic'));

    expect($piggyBank->transactions()->count())->toBe(1)
        ->and($piggyBank->fresh()->status)->toBe('active');
});

it('refuses another user', function () {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create(['currency' => 'USD']);
    emptyTestDeposit($piggyBank, 'manual_add', 50.00, '2026-09-01 09:00:00');

    emptyTestRequest($other, $piggyBank)->assertForbidden();

    expect($piggyBank->transactions()->count())->toBe(1)
        ->and($piggyBank->fresh()->status)->toBe('active');
});

it('offers the empty button on an active classic piggy bank only', function (string $status, bool $shown) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD', 'status' => $status]);

    $response = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk();

    $shown
        ? $response->assertSee('id="empty-piggy-bank-btn"', false)->assertSee(__('classic_empty_button'))
        : $response->assertDontSee('id="empty-piggy-bank-btn"', false);
})->with([
    'active' => ['active', true],
    'done' => ['done', false],
    'cancelled' => ['cancelled', false],
]);

it('reaches the empty endpoint through the turkish and french slugs', function (string $locale, string $piggyBanks, string $empty) {
    app()->setLocale($locale);
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'EUR']);
    emptyTestDeposit($piggyBank, 'manual_add', 30.00, '2026-09-01 09:00:00');

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/$locale/$piggyBanks/$piggyBank->id/$empty")
        ->assertSuccessful();

    expect($piggyBank->fresh()->status)->toBe('done');
})->with([
    'turkish' => ['tr', 'kumbaralarim', 'bosalt'],
    'french' => ['fr', 'mes-tirelires', 'vider'],
]);
