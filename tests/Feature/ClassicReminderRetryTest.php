<?php

use App\Jobs\SendClassicReminderJob;
use App\Mail\AdminRetryAlert;
use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * app:retry-failed-reminders for classic savings reminders (#680): the same retry rules,
 * cap and one-time admin alert as scheduled savings (#631). Each skip test runs beside a
 * control send that must be retried, so it cannot pass on code without a classic pass.
 */

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    config(['mail.admin_address' => 'ops@example.test']);
    Carbon::setTestNow(Carbon::parse('2026-10-14 08:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function failedClassicSend(int $attempts = 1, array $sendAttributes = [], array $piggyBankAttributes = [], array $userAttributes = []): ClassicReminderSend
{
    $user = User::factory()->create(array_merge(['timezone' => 'Europe/Paris'], $userAttributes));
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withClassicReminder()->create(array_merge(['currency' => 'EUR'], $piggyBankAttributes));

    return ClassicReminderSend::factory()->failed($attempts)->create(array_merge([
        'piggy_bank_id' => $piggyBank->id,
        'due_on' => '2026-10-14',
    ], $sendAttributes));
}

it('retries a failed classic reminder and claims it first', function () {
    $send = failedClassicSend(1);

    $this->artisan('app:retry-failed-reminders')
        ->expectsOutputToContain("Dispatched retry job for classic reminder #{$send->id} (attempt #2)")
        ->assertSuccessful();

    Queue::assertPushed(SendClassicReminderJob::class, 1);
    expect($send->fresh()->notification_statuses['email']['processing'])->toBeTrue();
});

it('skips a classic reminder that is not a failed one, beside a control that is retried', function (array $sendAttributes, array $piggyBankAttributes, array $userAttributes, string $reason) {
    $control = failedClassicSend(1);
    $skipped = failedClassicSend(1, $sendAttributes, $piggyBankAttributes, $userAttributes);

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Queue::assertPushed(SendClassicReminderJob::class, 1);
    expect($control->fresh()->notification_statuses['email']['processing'])->toBeTrue()
        ->and($skipped->fresh()->notification_statuses['email']['processing'] ?? false)->toBe($reason === 'being processed');
})->with([
    'already sent' => [['notification_statuses' => ['email' => ['sent' => true, 'sent_at' => '2026-10-14 07:00:00', 'processing' => false]]], [], [], 'already sent'],
    'being processed' => [['notification_statuses' => ['email' => ['sent' => false, 'sent_at' => null, 'processing' => true]]], [], [], 'being processed'],
    'never attempted' => [['notification_attempts' => ['email' => 0]], [], [], 'no previous attempts'],
    'rule switched off' => [[], ['classic_reminder_enabled' => false], [], 'reminder switched off'],
    'suspended user' => [[], [], ['suspended_at' => '2026-10-01 00:00:00'], 'user is suspended'],
    'done piggy bank' => [[], ['status' => 'done'], [], 'not active'],
    'outside the window' => [['due_on' => '2026-10-10'], [], [], 'too old'],
]);

it('skips a user who turned email reminders off, beside a control that is retried', function () {
    $control = failedClassicSend(1);
    $skipped = failedClassicSend(1);
    $skipped->piggyBank->user->forceFill(['notification_preferences' => ['email' => ['enabled' => false]]])->save();

    $this->artisan('app:retry-failed-reminders')
        ->expectsOutputToContain("Skipping classic reminder #{$skipped->id}: email notifications disabled")
        ->assertSuccessful();

    Queue::assertPushed(SendClassicReminderJob::class, 1);
    expect($control->fresh()->notification_statuses['email']['processing'])->toBeTrue();
});

it('stops after three attempts and alerts the admin once', function () {
    $send = failedClassicSend(3);

    $this->artisan('app:retry-failed-reminders')
        ->expectsOutputToContain("Classic reminder #{$send->id} gave up after 3 attempts; admin alerted")
        ->assertSuccessful();
    $this->artisan('app:retry-failed-reminders')
        ->expectsOutputToContain("Skipping classic reminder #{$send->id}: gave up after 3 attempts, admin already alerted")
        ->assertSuccessful();

    Queue::assertNotPushed(SendClassicReminderJob::class);
    Mail::assertSent(AdminRetryAlert::class, 1);
    Mail::assertSent(AdminRetryAlert::class, fn (AdminRetryAlert $mail) => $mail->hasTo('ops@example.test'));
    expect($send->fresh()->notification_statuses['email']['alerted_at'])->not->toBeNull();
});

it('says in the admin alert that a classic reminder failed', function () {
    $send = failedClassicSend(3);
    $send->piggyBank->update(['name' => 'Holiday Fund']);

    $mail = new AdminRetryAlert($send->fresh(), 3);
    $html = $mail->render();

    expect($mail->build()->subject)->toBe("🚨 3 failed email attempts for classic reminder ID {$send->id}")
        ->and($html)->toContain('Classic reminder ID')
        ->and($html)->toContain('Holiday Fund')
        ->and($html)->toContain('2026-10-14');
});
