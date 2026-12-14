<?php

use App\Jobs\SendSavingReminderJob;
use App\Mail\AdminRetryAlert;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * A saving due today whose email has failed `$attempts` job runs: the state
 * `SendSavingReminderJob::failed()` leaves behind.
 *
 * @param  array<string, mixed>  $email  overrides for the `email` status
 * @param  array<string, mixed>  $userAttributes
 */
function failedReminderSaving(int $attempts = 1, array $email = [], array $userAttributes = [], bool $archived = false): ScheduledSaving
{
    $user = User::factory()->create(array_merge(['language' => 'en'], $userAttributes));

    $piggyBank = PiggyBank::factory()->active()->create(['user_id' => $user->id]);

    $saving = ScheduledSaving::create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'amount' => 100,
        'status' => 'pending',
        'saving_date' => now()->toDateString(),
        'archived' => $archived,
    ]);

    $saving->forceFill([
        'notification_statuses' => json_encode([
            'email' => array_merge(['sent' => false, 'sent_at' => null, 'processing' => false], $email),
            'sms' => ['sent' => false, 'sent_at' => null],
            'push' => ['sent' => false, 'sent_at' => null],
        ]),
        'notification_attempts' => json_encode(['email' => $attempts, 'sms' => 0, 'push' => 0]),
    ])->save();

    return $saving;
}

function emailStatusOf(ScheduledSaving $saving): array
{
    return json_decode($saving->fresh()->notification_statuses, true)['email'];
}

test('a failed reminder is retried and marked as processing', function () {
    Queue::fake();
    $saving = failedReminderSaving(attempts: 1);

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
    expect(emailStatusOf($saving)['processing'])->toBeTrue();
});

test('a retry in flight is not dispatched a second time', function () {
    Queue::fake();
    failedReminderSaving(attempts: 1);

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();
    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
});

test('a reminder is not retried when it is :dataset', function (Closure $makeSaving) {
    Queue::fake();
    expect($makeSaving())->toBeInstanceOf(ScheduledSaving::class);

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Queue::assertNothingPushed();
})->with([
    'already sent' => fn () => failedReminderSaving(attempts: 1, email: ['sent' => true, 'sent_at' => now()->toDateTimeString()]),
    'never attempted' => fn () => failedReminderSaving(attempts: 0),
    'archived' => fn () => failedReminderSaving(attempts: 1, archived: true),
    'for a suspended user' => fn () => failedReminderSaving(attempts: 1, userAttributes: ['suspended_at' => now()]),
    // Set after creation: User::booted() turns every channel on when a user is created.
    'for a user with email reminders off' => fn () => tap(failedReminderSaving(attempts: 1), fn (ScheduledSaving $saving) => $saving->piggyBank->user->forceFill([
        'notification_preferences' => ['email' => ['enabled' => false], 'sms' => ['enabled' => true], 'push' => ['enabled' => true]],
    ])->save()),
]);

test('retries stop at three attempts and the admin is alerted once', function () {
    Queue::fake();
    Mail::fake();
    $saving = failedReminderSaving(attempts: 3);

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();
    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Queue::assertNothingPushed();
    Mail::assertSent(AdminRetryAlert::class, 1);
    Mail::assertSent(AdminRetryAlert::class, fn (AdminRetryAlert $mail) => $mail->hasTo('contact@akluma.com'));
    Mail::assertNotSent(AdminRetryAlert::class, fn (AdminRetryAlert $mail) => $mail->hasTo('your@email.com'));
    expect(emailStatusOf($saving)['alerted_at'])->not->toBeNull()
        ->and(emailStatusOf($saving)['sent'])->toBeFalse();
});

test('the admin alert goes to the configured address', function () {
    Queue::fake();
    Mail::fake();
    config(['mail.admin_address' => 'ops@example.test']);
    failedReminderSaving(attempts: 3);

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Mail::assertSent(AdminRetryAlert::class, fn (AdminRetryAlert $mail) => $mail->hasTo('ops@example.test'));
});

test('a refused admin alert neither stops other retries nor gets lost', function () {
    Queue::fake();
    Mail::extend('refusing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Postmark is unavailable.');
        }

        public function __toString(): string
        {
            return 'refusing';
        }
    });
    config(['mail.mailers.refusing' => ['transport' => 'refusing'], 'mail.default' => 'refusing']);

    $givenUp = failedReminderSaving(attempts: 3);
    $retryable = failedReminderSaving(attempts: 1);

    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Queue::assertPushed(SendSavingReminderJob::class, 1);
    expect(emailStatusOf($retryable)['processing'])->toBeTrue()
        ->and(emailStatusOf($givenUp))->not->toHaveKey('alerted_at');

    Mail::fake();
    $this->artisan('app:retry-failed-reminders')->assertSuccessful();

    Mail::assertSent(AdminRetryAlert::class, 1);
    expect(emailStatusOf($givenUp)['alerted_at'])->not->toBeNull();
});

test('the admin address falls back to contact@akluma.com when MAIL_ADMIN_ADDRESS is :dataset', function (?string $value, string $expected) {
    $set = function (?string $value): void {
        if ($value === null) {
            unset($_SERVER['MAIL_ADMIN_ADDRESS'], $_ENV['MAIL_ADMIN_ADDRESS']);
            putenv('MAIL_ADMIN_ADDRESS');

            return;
        }

        $_SERVER['MAIL_ADMIN_ADDRESS'] = $_ENV['MAIL_ADMIN_ADDRESS'] = $value;
        putenv("MAIL_ADMIN_ADDRESS={$value}");
    };

    $set($value);

    try {
        expect((require config_path('mail.php'))['admin_address'])->toBe($expected);
    } finally {
        $set(null);
    }
})->with([
    'missing' => [null, 'contact@akluma.com'],
    'empty' => ['', 'contact@akluma.com'],
    'set' => ['ops@example.test', 'ops@example.test'],
]);

test('the main reminder command leaves a reminder that already failed to the retry command, :dataset', function (int $attempts, array $email) {
    Queue::fake();
    $saving = failedReminderSaving(attempts: $attempts, email: $email);

    $this->artisan('app:send-saving-reminders', ['--date' => $saving->saving_date->toDateString(), '--force' => true])
        ->assertSuccessful();

    Queue::assertNothingPushed();
})->with([
    'after one failed attempt' => [1, []],
    'after the cap and the alert' => [3, ['alerted_at' => '2026-10-08 07:51:20']],
]);

test('the main reminder command reports a sent reminder as sent, not as attempted', function () {
    Queue::fake();
    $saving = failedReminderSaving(attempts: 1, email: ['sent' => true, 'sent_at' => '2026-10-08 06:30:00']);

    $this->artisan('app:send-saving-reminders', ['--date' => $saving->saving_date->toDateString(), '--force' => true])
        ->expectsOutputToContain("Skipping saving #{$saving->id}: email already sent")
        ->doesntExpectOutputToContain('already attempted')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});
