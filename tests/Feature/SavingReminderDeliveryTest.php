<?php

use App\Jobs\SendSavingReminderJob;
use App\Mail\SavingReminderMail;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * A saving in the state `SendSavingReminders` leaves it in after dispatching the job:
 * email not sent, `processing` set.
 */
function dispatchedSavingForDelivery(): ScheduledSaving
{
    $user = User::factory()->create(['language' => 'en']);

    $piggyBank = PiggyBank::factory()->active()->create(['user_id' => $user->id]);

    $saving = ScheduledSaving::create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'amount' => 100,
        'status' => 'pending',
        'saving_date' => now()->toDateString(),
        'archived' => false,
    ]);

    $saving->forceFill([
        'notification_statuses' => json_encode([
            'email' => ['sent' => false, 'sent_at' => null, 'processing' => true],
            'sms' => ['sent' => false, 'sent_at' => null],
            'push' => ['sent' => false, 'sent_at' => null],
        ]),
    ])->save();

    return $saving;
}

/**
 * Points the default mailer at a transport that refuses every message, the way Postmark
 * refuses an inactive recipient, so the real mailer renders the email and then throws.
 *
 * The queue is switched to `database`, as in production. On the test default `sync`, a
 * mailable that is queued instead of sent would still run and throw inline, and these
 * tests would pass on the bug they exist to catch (#631).
 */
function useRefusingMailTransport(): void
{
    config(['queue.default' => 'database']);

    Mail::extend('refusing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('You tried to send to recipient(s) that have been marked as inactive.');
        }

        public function __toString(): string
        {
            return 'refusing';
        }
    });

    config([
        'mail.mailers.refusing' => ['transport' => 'refusing'],
        'mail.default' => 'refusing',
    ]);
}

test('the reminder is sent inside the job, not queued as a second job', function () {
    Mail::fake();

    $saving = dispatchedSavingForDelivery();

    (new SendSavingReminderJob($saving))->handle();

    Mail::assertSent(SavingReminderMail::class);
    Mail::assertNothingQueued();

    $email = json_decode($saving->fresh()->notification_statuses, true)['email'];
    expect($email['sent'])->toBeTrue()
        ->and($email['processing'])->toBeFalse();
});

test('a refused delivery throws from the job and is not recorded as sent', function () {
    useRefusingMailTransport();

    $saving = dispatchedSavingForDelivery();

    expect(fn () => (new SendSavingReminderJob($saving))->handle())
        ->toThrow(TransportException::class);

    $fresh = $saving->fresh();
    expect(json_decode($fresh->notification_statuses, true)['email']['sent'])->toBeFalse()
        ->and($fresh->notification_attempts)->toBeNull();
});

test('a reminder that exhausts its tries is recorded as not sent with one attempt', function () {
    useRefusingMailTransport();

    $saving = dispatchedSavingForDelivery();
    $job = new SendSavingReminderJob($saving);

    try {
        $job->handle();
    } catch (TransportException $exception) {
        $job->failed($exception);
    }

    $fresh = $saving->fresh();
    $email = json_decode($fresh->notification_statuses, true)['email'];

    expect($email['sent'])->toBeFalse()
        ->and($email['sent_at'])->toBeNull()
        ->and($email['processing'])->toBeFalse()
        ->and(json_decode($fresh->notification_attempts, true)['email'])->toBe(1);
});

/**
 * Each case changes the saving after the job was dispatched, as a re-plan, a tick, a skip,
 * a status change or a suspension can between the command and the worker (#634). A control
 * saving goes through the same job in the same test and must be sent, so the test cannot
 * pass on code that sends nothing. The cases are strings rather than closures, because a
 * Closure-typed dataset parameter can arrive unresolved (#631).
 */
test('a reminder that stopped after dispatch is not sent when :dataset', function (string $change) {
    Mail::fake();

    $stopped = dispatchedSavingForDelivery();
    $control = dispatchedSavingForDelivery();
    $job = new SendSavingReminderJob($stopped);

    match ($change) {
        'the saving was archived by a re-plan' => $stopped->forceFill(['archived' => true])->save(),
        'the saving was marked saved' => $stopped->forceFill(['status' => 'saved'])->save(),
        'the saving was skipped' => $stopped->forceFill(['status' => 'skipped'])->save(),
        'the piggy bank was paused' => $stopped->piggyBank->forceFill(['status' => 'paused'])->save(),
        'the piggy bank is done' => $stopped->piggyBank->forceFill(['status' => 'done'])->save(),
        'the piggy bank was cancelled' => $stopped->piggyBank->forceFill(['status' => 'cancelled'])->save(),
        'the user was suspended' => $stopped->piggyBank->user->forceFill(['suspended_at' => now()])->save(),
    };

    $job->handle();
    (new SendSavingReminderJob($control))->handle();

    Mail::assertSent(SavingReminderMail::class, 1);
    Mail::assertSent(SavingReminderMail::class, fn (SavingReminderMail $mail) => $mail->scheduledSaving->id === $control->id);

    $fresh = $stopped->fresh();
    $email = json_decode($fresh->notification_statuses, true)['email'];

    expect($email['sent'])->toBeFalse()
        ->and($email['processing'])->toBeFalse()
        ->and($fresh->notification_attempts)->toBeNull();
})->with([
    'the saving was archived by a re-plan',
    'the saving was marked saved',
    'the saving was skipped',
    'the piggy bank was paused',
    'the piggy bank is done',
    'the piggy bank was cancelled',
    'the user was suspended',
]);

test('a reminder whose saving was deleted after dispatch stops without sending', function () {
    Mail::fake();

    $saving = dispatchedSavingForDelivery();
    $job = new SendSavingReminderJob($saving);
    $saving->delete();

    $job->handle();

    Mail::assertNothingSent();
});
