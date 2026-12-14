<?php

use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use Illuminate\Database\UniqueConstraintViolationException;

/*
 * The classic savings reminder's storage (#680): the rule on piggy_banks, reusing the two
 * day columns, and the send log whose unique key refuses a second send for the same day.
 */

it('stores a weekly rule on the weekday column only', function () {
    $piggyBank = PiggyBank::factory()->classic()->withClassicReminder('25.00', 'weeks', 5)->create()->fresh();

    expect($piggyBank->classic_reminder_amount)->toBe('25.00')
        ->and($piggyBank->classic_reminder_frequency)->toBe('weeks')
        ->and($piggyBank->classic_reminder_enabled)->toBeTrue()
        ->and($piggyBank->classic_reminder_changed_at)->toBeInstanceOf(Carbon\Carbon::class)
        ->and($piggyBank->reminder_weekday)->toBe(5)
        ->and($piggyBank->reminder_day_of_month)->toBeNull();
});

it('stores a monthly rule on the day of month column only', function () {
    $piggyBank = PiggyBank::factory()->classic()->withClassicReminder('50.00', 'months', 31)->create()->fresh();

    expect($piggyBank->classic_reminder_frequency)->toBe('months')
        ->and($piggyBank->reminder_day_of_month)->toBe(31)
        ->and($piggyBank->reminder_weekday)->toBeNull();
});

it('leaves the reminder switched off on a classic piggy bank without a rule', function () {
    $piggyBank = PiggyBank::factory()->classic()->create()->fresh();

    expect($piggyBank->classic_reminder_enabled)->toBeFalse()
        ->and($piggyBank->classic_reminder_amount)->toBeNull()
        ->and($piggyBank->classic_reminder_frequency)->toBeNull();
});

it('reads the send log back with its JSON as arrays', function () {
    $send = ClassicReminderSend::factory()->failed(2)->create()->fresh();

    expect($send->piggyBank->classicReminderSends->pluck('id')->all())->toBe([$send->id])
        ->and($send->notification_attempts)->toBe(['email' => 2])
        ->and($send->notification_statuses['email']['sent'])->toBeFalse();
});

it('refuses a second send row for the same piggy bank and day', function () {
    $send = ClassicReminderSend::factory()->create();

    ClassicReminderSend::factory()->create([
        'piggy_bank_id' => $send->piggy_bank_id,
        'due_on' => $send->due_on,
    ]);
})->throws(UniqueConstraintViolationException::class);

it('deletes the send log with its piggy bank', function () {
    $send = ClassicReminderSend::factory()->create();

    $send->piggyBank->delete();

    expect(ClassicReminderSend::query()->count())->toBe(0);
});
