<?php

use App\Jobs\SendClassicReminderJob;
use App\Jobs\SendSavingReminderJob;
use App\Mail\ClassicReminderMail;
use App\Mail\ClassicReminderPausedMail;
use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/*
 * The classic phase of app:send-saving-reminders (#680). Every test freezes the clock at an
 * explicit UTC instant and runs the command without --force and with test mode off, as
 * saving-reminder-pipeline.md ("Testing traps") requires. The test environment runs on
 * Europe/Istanbul, so the zones here are chosen so Istanbul's date would give the wrong day.
 */

beforeEach(function () {
    config(['app.reminders_test_mode' => false]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A classic piggy bank with a switched-on rule, saved long before the dates under test.
 */
function classicReminderFor(string $timezone, string $frequency = 'weeks', int $day = 5, array $attributes = [], array $userAttributes = []): PiggyBank
{
    $user = User::factory()->create(array_merge(['timezone' => $timezone, 'language' => 'en'], $userAttributes));

    return PiggyBank::factory()->for($user)->classic()->withClassicReminder('50.00', $frequency, $day)->create(array_merge([
        'currency' => 'EUR',
        'classic_reminder_changed_at' => Carbon::parse('2026-01-01 12:00:00', 'UTC'),
    ], $attributes));
}

function runRemindersAt(string $utcInstant): void
{
    Carbon::setTestNow(Carbon::parse($utcInstant, 'UTC'));
    test()->artisan('app:send-saving-reminders')->assertSuccessful();
}

function refuseAllMail(): void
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

    config(['mail.mailers.refusing' => ['transport' => 'refusing'], 'mail.default' => 'refusing']);
}

describe('when a reminder goes out', function () {
    beforeEach(fn () => Queue::fake());

    it('sends a weekly rule at 9am local on its weekday', function () {
        $piggyBank = classicReminderFor('Europe/Paris');

        // Friday 16 October 2026, 09:00 in Paris
        runRemindersAt('2026-10-16 07:00:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        $send = ClassicReminderSend::sole();
        expect($send->piggy_bank_id)->toBe($piggyBank->id)
            ->and($send->due_on->toDateString())->toBe('2026-10-16')
            ->and($send->amount)->toBe('50.00')
            ->and($send->notification_statuses['email']['processing'])->toBeTrue();
    });

    it('sends nothing outside the 9 o\'clock hour or on another day', function (string $instant, string $controlZone, int $controlWeekday) {
        classicReminderFor('Europe/Paris');
        // A rule that is due at this very instant, so the pass does send
        $control = classicReminderFor($controlZone, 'weeks', $controlWeekday);

        runRemindersAt($instant);

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        expect(ClassicReminderSend::pluck('piggy_bank_id')->all())->toBe([$control->id]);
    })->with([
        'Friday 08:59 in Paris, beside Friday 09:59 in Istanbul' => ['2026-10-16 06:59:00', 'Europe/Istanbul', 5],
        'Friday 10:00 in Paris, beside Friday 09:00 in London' => ['2026-10-16 08:00:00', 'Europe/London', 5],
        'Thursday 09:00 in Paris, beside a Thursday rule' => ['2026-10-15 07:00:00', 'Europe/Paris', 4],
    ]);

    it('sends a monthly rule on its day', function () {
        classicReminderFor('Europe/Paris', 'months', 5);

        // Thursday 5 November 2026, 09:00 in Paris (UTC+1 after the clocks change)
        runRemindersAt('2026-11-05 08:00:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
    });

    it('sends day 31 on the last day of shorter months', function (string $instant, string $dueOn) {
        classicReminderFor('UTC', 'months', 31);

        runRemindersAt($instant);

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        expect(ClassicReminderSend::sole()->due_on->toDateString())->toBe($dueOn);
    })->with([
        '28 February 2027' => ['2027-02-28 09:00:00', '2027-02-28'],
        '30 April 2027' => ['2027-04-30 09:00:00', '2027-04-30'],
    ]);

    it('sends on the local date of a zone ahead of UTC, not a day late', function () {
        // 19:00 UTC on Thursday 15 October is 09:00 on Friday 16 October in Kiritimati (UTC+14),
        // and still Thursday in both UTC and Istanbul
        classicReminderFor('Pacific/Kiritimati');

        runRemindersAt('2026-10-15 19:00:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        expect(ClassicReminderSend::sole()->due_on->toDateString())->toBe('2026-10-16');
    });

    it('sends only once however many passes run in the 9 o\'clock hour', function () {
        classicReminderFor('Europe/Paris');

        runRemindersAt('2026-10-16 07:00:00');
        runRemindersAt('2026-10-16 07:05:00');
        runRemindersAt('2026-10-16 07:55:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        expect(ClassicReminderSend::count())->toBe(1);
    });

    it('waits for the next matching day when the rule is saved on a matching day', function () {
        classicReminderFor('Europe/Paris', attributes: [
            'classic_reminder_changed_at' => Carbon::parse('2026-10-16 06:30:00', 'UTC'),
        ]);

        runRemindersAt('2026-10-16 07:00:00');
        Queue::assertNotPushed(SendClassicReminderJob::class);

        runRemindersAt('2026-10-23 07:00:00');
        Queue::assertPushed(SendClassicReminderJob::class, 1);
    });

    it('sends classic reminders on a day with no scheduled savings at all', function () {
        expect(ScheduledSaving::count())->toBe(0);
        classicReminderFor('Europe/Paris');

        runRemindersAt('2026-10-16 07:00:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
    });

    it('sends a scheduled and a classic reminder for the same day side by side', function () {
        $piggyBank = classicReminderFor('Europe/Paris');
        $scheduled = PiggyBank::factory()->for($piggyBank->user)->active()->create();
        ScheduledSaving::create([
            'piggy_bank_id' => $scheduled->id, 'saving_number' => 1, 'amount' => 100,
            'status' => 'pending', 'saving_date' => '2026-10-16', 'archived' => false,
        ]);

        runRemindersAt('2026-10-16 07:00:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        Queue::assertPushed(SendSavingReminderJob::class, 1);
    });

    it('sends --date\'s reminders at any hour with --force', function () {
        classicReminderFor('Europe/Paris');
        Carbon::setTestNow(Carbon::parse('2026-10-12 15:00:00', 'UTC'));

        $this->artisan('app:send-saving-reminders --date=2026-10-16 --force')->assertSuccessful();

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        expect(ClassicReminderSend::sole()->due_on->toDateString())->toBe('2026-10-16');
    });
});

describe('when no reminder goes out', function () {
    // Each test runs beside a control rule that must go out in the same pass, so a skip
    // can only pass on code that sends classic reminders at all.
    beforeEach(function () {
        Queue::fake();
        $this->control = classicReminderFor('Europe/Paris');
    });

    function assertOnlyControlSent(PiggyBank $control): void
    {
        Queue::assertPushed(SendClassicReminderJob::class, 1);
        expect(ClassicReminderSend::pluck('piggy_bank_id')->all())->toBe([$control->id]);
    }

    it('skips the reminder', function (array $attributes, array $userAttributes) {
        classicReminderFor('Europe/Paris', attributes: $attributes, userAttributes: $userAttributes);

        runRemindersAt('2026-10-16 07:00:00');

        assertOnlyControlSent($this->control);
    })->with([
        'switched off' => [['classic_reminder_enabled' => false], []],
        'done' => [['status' => 'done'], []],
        'cancelled' => [['status' => 'cancelled'], []],
        'suspended user' => [[], ['suspended_at' => '2026-10-01 00:00:00']],
    ]);

    it('skips a user who turned email reminders off', function () {
        $piggyBank = classicReminderFor('Europe/Paris');
        $piggyBank->user->forceFill(['notification_preferences' => ['email' => ['enabled' => false]]])->save();

        runRemindersAt('2026-10-16 07:00:00');

        assertOnlyControlSent($this->control);
    });

    it('skips a piggy bank whose balance already meets its target', function () {
        $piggyBank = classicReminderFor('Europe/Paris', attributes: ['classic_target' => 100]);
        $piggyBank->transactions()->create(['user_id' => $piggyBank->user_id, 'type' => 'manual_add', 'amount' => 100]);

        runRemindersAt('2026-10-16 07:00:00');

        assertOnlyControlSent($this->control);
    });

    it('skips a reminder whose earlier attempt failed, leaving it to the retry command', function () {
        $piggyBank = classicReminderFor('Europe/Paris');
        ClassicReminderSend::factory()->failed(1)->create(['piggy_bank_id' => $piggyBank->id, 'due_on' => '2026-10-16']);

        runRemindersAt('2026-10-16 07:00:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        expect(ClassicReminderSend::where('piggy_bank_id', $piggyBank->id)->sole()->notification_attempts['email'])->toBe(1)
            ->and(ClassicReminderSend::where('piggy_bank_id', $this->control->id)->exists())->toBeTrue();
    });
});

describe('when a rule goes quiet (#790)', function () {
    // Every test runs beside a fresh control rule due in the same pass, so a pause can only
    // be told apart from a pass that sends nothing at all.
    beforeEach(function () {
        Queue::fake();
        Mail::fake();
        $this->control = classicReminderFor('Europe/Paris');
    });

    /**
     * Send rows for the $count reminders before $dueOn, a week or a month apart, each
     * written at 07:00 UTC on its date (09:00 in Paris).
     *
     * @return array<int, ClassicReminderSend> Newest first
     */
    function remindersBefore(PiggyBank $piggyBank, string $dueOn, int $count, bool $sent = true): array
    {
        $rows = [];

        foreach (range(1, $count) as $back) {
            $date = $piggyBank->classic_reminder_frequency === 'weeks'
                ? Carbon::parse($dueOn)->subWeeks($back)
                : Carbon::parse($dueOn)->subMonthsNoOverflow($back);

            $rows[] = ClassicReminderSend::factory()->create([
                'piggy_bank_id' => $piggyBank->id,
                'due_on' => $date->toDateString(),
                'amount' => '50.00',
                'notification_statuses' => ['email' => ['sent' => $sent, 'sent_at' => $sent ? $date->toDateString().' 07:00:00' : null, 'processing' => false]],
                'notification_attempts' => ['email' => 1],
                'created_at' => $date->toDateString().' 07:00:00',
            ]);
        }

        return $rows;
    }

    function moneyMovedAt(PiggyBank $piggyBank, string $utcInstant, string $type = 'manual_add'): void
    {
        PiggyBankTransaction::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'user_id' => $piggyBank->user_id,
            'type' => $type,
            'amount' => $type === 'manual_add' ? 20 : -20,
            'created_at' => $utcInstant,
        ]);
    }

    function assertPaused(PiggyBank $piggyBank, PiggyBank $control, string $dueOn): void
    {
        Queue::assertPushed(SendClassicReminderJob::class, 1);
        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeFalse()
            ->and(ClassicReminderSend::where('piggy_bank_id', $piggyBank->id)->where('due_on', $dueOn)->exists())->toBeFalse()
            ->and(ClassicReminderSend::where('piggy_bank_id', $control->id)->exists())->toBeTrue()
            ->and($control->fresh()->classic_reminder_enabled)->toBeTrue();

        Mail::assertQueued(ClassicReminderPausedMail::class, 1);
        Mail::assertQueued(ClassicReminderPausedMail::class, fn (ClassicReminderPausedMail $mail) => $mail->hasTo($piggyBank->user->email)
            && $mail->piggyBankId === $piggyBank->id
            && $mail->locale === 'en'
            && $mail->afterCommit === true);
    }

    function assertNotPaused(PiggyBank $piggyBank, string $dueOn): void
    {
        Queue::assertPushed(SendClassicReminderJob::class, 2);
        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeTrue()
            ->and(ClassicReminderSend::where('piggy_bank_id', $piggyBank->id)->where('due_on', $dueOn)->exists())->toBeTrue();

        Mail::assertNothingQueued();
    }

    it('switches a weekly rule off after 12 reminders with no money in or out', function () {
        $piggyBank = classicReminderFor('Europe/Paris');
        remindersBefore($piggyBank, '2026-10-16', 12);

        runRemindersAt('2026-10-16 07:00:00');

        assertPaused($piggyBank, $this->control, '2026-10-16');
        expect($piggyBank->fresh()->classic_reminder_changed_at->toDateTimeString())->toBe('2026-01-01 12:00:00');
    });

    it('switches a monthly rule off after 6 reminders with no money in or out', function () {
        $piggyBank = classicReminderFor('Europe/Paris', 'months', 16);
        remindersBefore($piggyBank, '2026-10-16', 6);

        runRemindersAt('2026-10-16 07:00:00');

        assertPaused($piggyBank, $this->control, '2026-10-16');
        Mail::assertQueued(ClassicReminderPausedMail::class, fn (ClassicReminderPausedMail $mail) => $mail->reminderCount === 6);
    });

    it('sends the reminder when fewer reminders than the limit went out', function (string $frequency, int $day, int $count) {
        $piggyBank = classicReminderFor('Europe/Paris', $frequency, $day);
        remindersBefore($piggyBank, '2026-10-16', $count);

        runRemindersAt('2026-10-16 07:00:00');

        assertNotPaused($piggyBank, '2026-10-16');
    })->with([
        '11 weekly' => ['weeks', 5, 11],
        '5 monthly' => ['months', 16, 5],
    ]);

    it('sends the reminder when money moved after the oldest counted reminder', function (string $instant, string $type) {
        $piggyBank = classicReminderFor('Europe/Paris');
        remindersBefore($piggyBank, '2026-10-16', 12);
        moneyMovedAt($piggyBank, $instant, $type);

        runRemindersAt('2026-10-16 07:00:00');

        assertNotPaused($piggyBank, '2026-10-16');
    })->with([
        'a deposit at the moment of the oldest reminder' => ['2026-07-24 07:00:00', 'manual_add'],
        'a withdrawal last week' => ['2026-10-10 12:00:00', 'manual_withdraw'],
    ]);

    it('pauses when the only money moved before the oldest counted reminder', function () {
        $piggyBank = classicReminderFor('Europe/Paris');
        remindersBefore($piggyBank, '2026-10-16', 12);
        moneyMovedAt($piggyBank, '2026-07-24 06:59:59');

        runRemindersAt('2026-10-16 07:00:00');

        assertPaused($piggyBank, $this->control, '2026-10-16');
    });

    it('does not count reminders from before the rule was last switched on', function () {
        // Switched on again on Saturday 25 July: only the 11 reminders after it count
        $piggyBank = classicReminderFor('Europe/Paris', attributes: ['classic_reminder_changed_at' => Carbon::parse('2026-07-25 10:00:00', 'UTC')]);
        remindersBefore($piggyBank, '2026-10-16', 12);

        runRemindersAt('2026-10-16 07:00:00');

        assertNotPaused($piggyBank, '2026-10-16');
    });

    it('does not count reminders that never reached the inbox', function () {
        $piggyBank = classicReminderFor('Europe/Paris');
        remindersBefore($piggyBank, '2026-10-09', 11);
        remindersBefore($piggyBank, '2026-10-16', 1, sent: false);

        runRemindersAt('2026-10-16 07:00:00');

        assertNotPaused($piggyBank, '2026-10-16');
    });

    it('does not pause on a later pass the day the 12th reminder went out', function () {
        $piggyBank = classicReminderFor('Europe/Paris');
        remindersBefore($piggyBank, '2026-10-16', 11);
        remindersBefore($piggyBank, '2026-10-23', 1);

        // 09:05 in Paris on the day of the 12th reminder; only the control is still due
        runRemindersAt('2026-10-16 07:05:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        Mail::assertNothingQueued();
        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeTrue();
    });

    it('leaves the rule on for a user with email reminders off', function () {
        $piggyBank = classicReminderFor('Europe/Paris');
        $piggyBank->user->forceFill(['notification_preferences' => ['email' => ['enabled' => false]]])->save();
        remindersBefore($piggyBank, '2026-10-16', 12);

        runRemindersAt('2026-10-16 07:00:00');

        Queue::assertPushed(SendClassicReminderJob::class, 1);
        Mail::assertNothingQueued();
        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeTrue();
    });
});

describe('the job and the email', function () {
    it('tells the saver in their language why the reminder was paused', function () {
        $piggyBank = classicReminderFor('Europe/Paris', userAttributes: ['language' => 'fr']);
        $piggyBank->update(['name' => 'Vélo']);

        $mail = (new ClassicReminderPausedMail($piggyBank->user, $piggyBank, 12))->locale('fr');

        $mail->assertHasSubject('Nous avons mis en pause votre rappel pour Vélo');
        $mail->assertSeeInHtml('Akluma vous a envoyé 12 rappels pour votre tirelire « Vélo »', false);
        $mail->assertSeeInText("activez « Rappel d'épargne » dans ses paramètres");
        $mail->assertSeeInHtml('/fr/', false);
        $mail->assertSeeInHtml('Arrêter tous les e-mails de rappel');
    });

    function claimedSendFor(PiggyBank $piggyBank): ClassicReminderSend
    {
        return ClassicReminderSend::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'due_on' => '2026-10-16',
            'amount' => $piggyBank->classic_reminder_amount,
            'notification_statuses' => ['email' => ['sent' => false, 'sent_at' => null, 'processing' => true]],
        ]);
    }

    it('sends the email inside the job and records it as sent', function () {
        Mail::fake();
        $send = claimedSendFor(classicReminderFor('Europe/Paris'));

        (new SendClassicReminderJob($send))->handle();

        Mail::assertSent(ClassicReminderMail::class);
        Mail::assertNothingQueued();
        $send->refresh();
        expect($send->notification_statuses['email']['sent'])->toBeTrue()
            ->and($send->notification_statuses['email']['processing'])->toBeFalse()
            ->and($send->notification_attempts['email'])->toBe(1);
    });

    it('sends nothing when the rule was switched off after the reminder was claimed', function () {
        Mail::fake();
        $piggyBank = classicReminderFor('Europe/Paris');
        $send = claimedSendFor($piggyBank);
        $piggyBank->update(['classic_reminder_enabled' => false]);

        (new SendClassicReminderJob($send))->handle();

        Mail::assertNothingSent();
        $send->refresh();
        expect($send->notification_statuses['email']['sent'])->toBeFalse()
            ->and($send->notification_statuses['email']['processing'])->toBeFalse()
            ->and($send->notification_attempts['email'])->toBe(0);
    });

    it('records a refused delivery as one failed attempt, not as sent', function () {
        refuseAllMail();
        $send = claimedSendFor(classicReminderFor('Europe/Paris'));
        $job = new SendClassicReminderJob($send);

        try {
            $job->handle();
        } catch (TransportException $exception) {
            $job->failed($exception);
        }

        $send->refresh();
        expect($send->notification_statuses['email']['sent'])->toBeFalse()
            ->and($send->notification_statuses['email']['processing'])->toBeFalse()
            ->and($send->notification_attempts['email'])->toBe(1);
    });

    it('names the amount and the piggy bank, and links to a pre-filled add form', function (string $locale, string $expectedText) {
        $piggyBank = classicReminderFor('Europe/Paris', userAttributes: ['language' => $locale]);
        $piggyBank->update(['name' => 'Holiday Fund']);
        $send = claimedSendFor($piggyBank->fresh());
        app()->setLocale($locale);

        $html = (new ClassicReminderMail($piggyBank->user, $piggyBank->fresh(), $send))->locale($locale)->render();

        expect($html)->toContain('Holiday Fund')
            ->and($html)->toContain($expectedText)
            ->and($html)->toContain(__('classic_reminder_email_saved_button', [], $locale))
            ->and($html)->toContain('?add=50.00');
    })->with([
        'English' => ['en', 'every Friday'],
        'French' => ['fr', 'chaque vendredi'],
        'Turkish' => ['tr', 'her Cuma'],
    ]);

    it('puts a whole amount in the link for a currency without decimals', function () {
        $piggyBank = classicReminderFor('Europe/Paris', 'months', 5, ['currency' => 'XOF', 'classic_reminder_amount' => '5000']);
        $send = claimedSendFor($piggyBank);

        $html = (new ClassicReminderMail($piggyBank->user, $piggyBank, $send))->locale('en')->render();

        expect($html)->toContain('?add=5000"')
            ->and($html)->toContain('day 5 of every month');
    });
});
