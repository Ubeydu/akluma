<?php

namespace App\Mail;

use App\Mail\Concerns\StopsReminderEmails;
use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent once when app:send-saving-reminders switches a classic reminder off because its last
 * reminders went out with no money in or out (#790).
 *
 * Queued, unlike the reminders themselves, and only after the transaction that switched the
 * rule off commits. It has no send-log row and no admin alert: Laravel's own job retries
 * are all it gets, and if it fails for good it lands in failed_jobs while the reminder
 * stays off.
 */
class ClassicReminderPausedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, StopsReminderEmails;

    public int $piggyBankId;

    public string $piggyBankName;

    /**
     * Only the piggy bank's id and name are kept, never the model (#839): a piggy bank
     * deleted while this email waits in the queue would make the worker fail to restore it,
     * and $deleteWhenMissingModels is not read from a mailable.
     */
    public function __construct(
        public User $user,
        PiggyBank $piggyBank,
        public int $reminderCount,
    ) {
        $this->piggyBankId = $piggyBank->id;
        $this->piggyBankName = $piggyBank->name;

        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('classic_reminder_paused_email_subject', ['name' => $this->piggyBankName]),
        );
    }

    public function content(): Content
    {
        $locale = $this->user->language ?? app()->getLocale();

        return new Content(
            markdown: 'emails.classic-reminder-paused',
            with: [
                'piggyBankUrl' => localizedRoute('localized.piggy-banks.show', ['piggy_id' => $this->piggyBankId], $locale),
                'stopRemindersUrl' => $this->stopRemindersUrl(),
            ],
        );
    }
}
