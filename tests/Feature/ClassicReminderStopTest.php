<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The classic savings reminder ends by itself (#680): a deposit that brings the balance to
 * the target switches it off for good, a later withdrawal leaves it off, and emptying the
 * piggy bank switches it off with the status.
 */

beforeEach(function () {
    app()->setLocale('en');
});

function moveReminderMoney(User $user, PiggyBank $piggyBank, string $type, string $amount)
{
    return actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", ['type' => $type, 'amount' => $amount]);
}

function remindedClassic(User $user, ?float $target, float $balance): PiggyBank
{
    $factory = PiggyBank::factory()->for($user)->classic()->withClassicReminder('50.00', 'weeks', 5);
    $piggyBank = ($target === null ? $factory : $factory->withTarget($target))->create(['currency' => 'EUR']);

    if ($balance > 0) {
        $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => $balance]);
    }

    return $piggyBank;
}

it('switches the reminder off when a deposit reaches the target, and says so', function (string $amount, string $goalMessage) {
    $user = User::factory()->create();
    $piggyBank = remindedClassic($user, 500, 450);

    moveReminderMoney($user, $piggyBank, 'manual_add', $amount)
        ->assertSuccessful()
        ->assertJsonPath('goal_reached', true)
        ->assertJsonPath('reminder_stopped', true)
        ->assertJsonPath('reminder_summary', __('classic_reminder_summary_off_target'))
        ->assertJsonPath('message', __($goalMessage).' '.__('classic_reminder_stopped_at_target'));

    expect($piggyBank->fresh()->classic_reminder_enabled)->toBeFalse();
})->with([
    'exactly on the target' => ['50.00', 'You reached your goal!'],
    'past the target' => ['80.00', 'You saved more than your goal!'],
]);

it('keeps the reminder on for a deposit below the target', function () {
    $user = User::factory()->create();
    $piggyBank = remindedClassic($user, 500, 400);

    moveReminderMoney($user, $piggyBank, 'manual_add', '50.00')
        ->assertJsonPath('reminder_stopped', false)
        ->assertJsonPath('message', __('You successfully added money to your piggy bank'));

    expect($piggyBank->fresh()->classic_reminder_enabled)->toBeTrue();
});

it('keeps the reminder on without a target, however much is saved', function () {
    $user = User::factory()->create();
    $piggyBank = remindedClassic($user, null, 0);

    moveReminderMoney($user, $piggyBank, 'manual_add', '9000.00')->assertJsonPath('reminder_stopped', false);

    expect($piggyBank->fresh()->classic_reminder_enabled)->toBeTrue();
});

it('leaves the reminder off after a later withdrawal takes the balance below the target', function () {
    $user = User::factory()->create();
    $piggyBank = remindedClassic($user, 500, 450);

    moveReminderMoney($user, $piggyBank, 'manual_add', '50.00')->assertJsonPath('reminder_stopped', true);
    moveReminderMoney($user, $piggyBank, 'manual_withdraw', '100.00')->assertJsonPath('reminder_stopped', false);

    expect($piggyBank->fresh()->classic_reminder_enabled)->toBeFalse();
});

it('does not mention the reminder when it was already off', function () {
    $user = User::factory()->create();
    $piggyBank = remindedClassic($user, 500, 450);
    $piggyBank->update(['classic_reminder_enabled' => false]);

    moveReminderMoney($user, $piggyBank, 'manual_add', '50.00')
        ->assertJsonPath('reminder_stopped', false)
        ->assertJsonPath('message', __('You reached your goal!'));
});

it('appends the line to the plain form\'s flash message too', function () {
    $user = User::factory()->create();
    $piggyBank = remindedClassic($user, 500, 450);

    actingAs($user)
        ->post("/en/piggy-banks/$piggyBank->id/add-remove-money", ['type' => 'manual_add', 'amount' => '50.00'])
        ->assertSessionHas('success', __('You reached your goal!').' '.__('classic_reminder_stopped_at_target'));
});

it('switches the reminder off when the piggy bank is emptied', function () {
    $user = User::factory()->create();
    $piggyBank = remindedClassic($user, null, 120);

    actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/empty")
        ->assertSuccessful();

    $piggyBank->refresh();

    expect($piggyBank->status)->toBe('done')
        ->and($piggyBank->classic_reminder_enabled)->toBeFalse()
        ->and($piggyBank->classic_reminder_amount)->toBe('50.00');
});
